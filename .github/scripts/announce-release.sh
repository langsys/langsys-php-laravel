#!/usr/bin/env bash
# Announce a version of this package in the Langsys Logs channel in
# Mattermost, as the langsys bot, once Packagist lists it (spec rule REL-1).
# The release workflow runs it after tagging and releasing the version
# (REL-2), and with NOTICE=failure when the release failed; CI and a manual
# run run it as a dry run.
#
# Environment:
#   TAG              the version's tag, as v2.0.0; a dry run without one
#                    announces the latest release
#   NOTICE           "failure" posts that the release failed instead
#   VERSION          for a failure notice, the version the run was releasing,
#                    once it knew it
#   GITHUB_RUN_ID    for a failure notice, the run that failed
#   PACKAGE          the Composer package, langsys/langsys-php-laravel
#   GITHUB_REPOSITORY, GH_TOKEN  to read the tag's release, or the run's
#                    jobs, with gh
#   DRY_RUN          "true" prints the payload instead of posting it
#                    ("false")
#   MATTERMOST_BASE_URL, MATTERMOST_BOT_TOKEN, MATTERMOST_BOT_CHANNEL_ID
#                    for a real run: the server's API root (ending in
#                    /api/v4), the bot's token and the channel; never printed
#   MATTERMOST_TIMEOUT
#                    seconds for the post (30)
#   HAS_MATTERMOST_BASE_URL, HAS_MATTERMOST_BOT_TOKEN,
#   HAS_MATTERMOST_BOT_CHANNEL_ID
#                    for a dry run, which is never handed the values: "true"
#                    for each secret that is set
#   PACKAGIST_WAIT, PACKAGIST_POLL, PACKAGIST_TIMEOUT
#                    seconds to wait for Packagist to list the version (600),
#                    between reads (20), and for one read (20)
#   PACKAGIST_REPO   Packagist's metadata host (https://repo.packagist.org)
#
# A real run comes after the version is out, or after the release failed, so
# nothing in it fails: every problem is a warning, and a version Packagist
# does not list in time is not announced, since customers cannot install it
# yet. A dry run is CI's check that this step works, so there a problem that
# would cost the announcement fails the run; a secret that is not set, or a
# version Packagist does not list, is only reported.
set -u -o pipefail
umask 077
DRY_RUN=${DRY_RUN:-false}

# The three secrets stay in this shell's own variables: no program it runs
# inherits them, and none is handed one as an argument, which the process
# list shows.
export -n MATTERMOST_BASE_URL MATTERMOST_BOT_TOKEN MATTERMOST_BOT_CHANNEL_ID

fail() {
    if [ "$DRY_RUN" = "true" ]; then
        echo "::error::$1"
        exit 1
    fi
    echo "::warning::$1, so Langsys Logs was not told"
    exit 0
}

for name in PACKAGE GITHUB_REPOSITORY; do
    [ -n "${!name:-}" ] || fail "$name is not set"
done

# The secrets that are not set, by name. A dry run is told only whether each
# is set. A real run that lacks one stops here, before any waiting.
missing=""
for name in MATTERMOST_BASE_URL MATTERMOST_BOT_TOKEN MATTERMOST_BOT_CHANNEL_ID; do
    if [ "$DRY_RUN" = "true" ]; then
        has="HAS_$name"
        [ "${!has:-}" = "true" ] || missing="${missing:+$missing, }$name"
    else
        [ -n "${!name:-}" ] || missing="${missing:+$missing, }$name"
    fi
done
[ "$DRY_RUN" = "true" ] || [ -z "$missing" ] || fail "The Mattermost bot secrets $missing are not set"

work=$(mktemp -d) || fail "No working folder could be made"
trap 'rm -rf "$work"' EXIT

if [ "${NOTICE:-}" = "failure" ]; then
    # A failed release is reported whatever HEAD's markers say, as the Langsys
    # API's deploy reports every failure, naming the run and the job that
    # failed. A merge carrying [bump:none] releases nothing, so nothing
    # failed to release.
    . "$(dirname "${BASH_SOURCE[0]}")/release-markers.sh"
    case "${GITHUB_RUN_ID:-}" in ""|*[!0-9]*) fail "GITHUB_RUN_ID is not a run's id" ;; esac
    case "${VERSION:-}" in *[!0-9.]*) fail "The version given is not a version" ;; esac
    if withholds_release HEAD; then
        echo "[bump:none] on HEAD: this merge released nothing, so no failure is reported"
        exit 0
    fi
    subject="the failure notice for $PACKAGE${VERSION:+ $VERSION}"
    gh api "repos/$GITHUB_REPOSITORY/actions/runs/$GITHUB_RUN_ID/jobs?per_page=100" \
        --jq '[.jobs[] | select(.conclusion == "failure") | .name][0] // empty' > "$work/job" 2> /dev/null \
        || : > "$work/job"
    [ -s "$work/job" ] || echo "the release" > "$work/job"
    jq -cn --arg package "$PACKAGE" --arg version "${VERSION:-}" --arg repo "$GITHUB_REPOSITORY" \
        --arg run "$GITHUB_RUN_ID" --rawfile job "$work/job" '{message: (
            "**\($package)\(if $version == "" then "" else " " + $version end)** release failed"
            + "\n[Run](https://github.com/\($repo)/actions/runs/\($run)) · failed in \($job | rtrimstr("\n"))"
        )}' > "$work/payload.json" && [ -s "$work/payload.json" ] \
        || fail "The failure notice could not be built"
else
    # A dry run without a tag takes the latest release's.
    if [ -z "${TAG:-}" ]; then
        [ "$DRY_RUN" = "true" ] || fail "No tag was given"
        gh api "repos/$GITHUB_REPOSITORY/releases/latest" > "$work/latest.json" 2> /dev/null \
            || fail "The latest release could not be read"
        TAG=$(jq -r '.tag_name // empty' "$work/latest.json")
        [ -n "$TAG" ] || fail "The latest release could not be read"
    fi

    # Only a version's name goes on: a line break in a tag typed into a manual
    # run never reaches a log line, where it could start a workflow command.
    case "$TAG" in
        *[!A-Za-z0-9._+-]*) fail "The tag given is not a version tag" ;;
    esac
    subject="$PACKAGE $TAG"

    # Each read is bounded and never retried, so a Packagist that never
    # answers ends in the warning below, within the step's time limit.
    listed() {
        curl -fsS --max-time "${PACKAGIST_TIMEOUT:-20}" --retry 0 "${PACKAGIST_REPO:-https://repo.packagist.org}/p2/$PACKAGE.json" 2> /dev/null \
            | jq -e --arg package "$PACKAGE" --arg tag "$TAG" 'any(.packages[$package][]?; .version == $tag)' > /dev/null 2>&1
    }

    on_packagist=true
    deadline=$((SECONDS + ${PACKAGIST_WAIT:-600}))
    until listed; do
        if [ "$SECONDS" -ge "$deadline" ]; then
            [ "$DRY_RUN" = "true" ] || fail "Packagist does not list $subject yet"
            echo "::warning::Packagist does not list $subject; a real run would not announce it"
            on_packagist=false
            break
        fi
        sleep "${PACKAGIST_POLL:-20}"
    done
    [ "$on_packagist" = true ] && echo "Packagist lists $subject"

    # The tag's release gives the notes; a tag with no release reads as one
    # with empty notes. The release goes from gh to a file, and from the file
    # to jq: never through a variable or an argument, which Linux refuses over
    # 128 KiB, while notes can hold 125,000 characters.
    if ! gh api "repos/$GITHUB_REPOSITORY/releases/tags/$TAG" > "$work/found.json" 2> "$work/gh.err"; then
        grep -q 'HTTP 404' "$work/gh.err" || fail "The release of $TAG could not be read"
        echo '{}' > "$work/found.json"
    fi
    jq --arg tag "$TAG" '{release: (. + {tag_name: $tag})}' "$work/found.json" > "$work/release.json" \
        || fail "The release of $TAG could not be read"

    # jq builds the whole message from the file, so nothing in the notes can
    # break the JSON or the shell. Every step over the whole notes is linear,
    # since they can hold 125,000 characters; jq's regular expressions see
    # only the cut. The notes:
    # - lose carriage returns and trailing white space, and when empty leave
    #   the post ending at the links;
    # - come last, after the links, as the Langsys API's deploy notice puts
    #   its changes after its facts: a code block or a list the cut leaves
    #   open runs to the end of the post and holds only notes, so nothing is
    #   added to close it;
    # - are cut at 3,000 code points, ending in an ellipsis;
    # - have a zero-width space after every @ followed by all, channel or
    #   here, in any letter case, so the post notifies no one however
    #   Mattermost splits the word. Mattermost decodes character references
    #   before it looks for mentions, and joins the text around them, so the
    #   @ counts as itself, as a decimal or hexadecimal reference with any
    #   leading zeros or as &commat;, and each letter as itself or its
    #   reference; the space goes after the @ as written.
    jq -c --arg package "$PACKAGE" --arg repo "$GITHUB_REPOSITORY" '
        def without_trailing_space:
            explode as $c
            | (first(range($c | length - 1; -1; -1) | select($c[.] | IN(9, 10, 11, 12, 13, 32) | not)) // -1) as $last
            | $c[0:$last + 1] | implode;
        def hex: [(. / 16 | floor), (. % 16)] | map("0123456789abcdef"[.:. + 1]) | add;
        def letter: explode[0] as $c | [$c, $c - 32]
            | "(?:\([$c] | implode)" + (map("|&#0*\(.);|&#x0*\(hex);") | add) + ")";
        def mention: "(?<at>@|&#0*64;|&#x0*40;|&commat;)(?<word>"
            + (["all", "channel", "here"] | map(split("") | map(letter) | add) | join("|")) + ")";
        def quiet_mentions: gsub(mention; "\(.at)\u200b\(.word)"; "i");
        .release.tag_name as $tag
        | (.release.body // "" | split("\r") | join("") | without_trailing_space) as $notes
        | (if ($notes | length) > 3000 then $notes[0:3000] + "…" else $notes end | quiet_mentions) as $notes
        | {message: (
            "**\($package) \($tag | ltrimstr("v"))** released"
            + "\n[Packagist](https://packagist.org/packages/\($package)#\($tag))"
            + " · [Release notes](https://github.com/\($repo)/releases/tag/\($tag))"
            + (if $notes == "" then "" else "\n\n" + $notes end)
        )}' "$work/release.json" > "$work/payload.json" && [ -s "$work/payload.json" ] \
        || fail "The message for $subject could not be built"
fi

if [ "$DRY_RUN" = "true" ]; then
    if [ -z "$missing" ]; then
        echo "Dry run: the Mattermost bot secrets are set. This is what would be posted:"
    else
        echo "::warning::Dry run: the Mattermost bot secrets $missing are not set. This is what would be posted:"
    fi
    # A notes line starting with :: is not a workflow command while it prints.
    # The channel shows as its secret's name: a run outside GitHub masks
    # nothing.
    token=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')
    echo "::stop-commands::$token"
    jq '{channel_id: "<MATTERMOST_BOT_CHANNEL_ID>"} + .' "$work/payload.json"
    echo "::$token::"
    exit 0
fi

# curl reads the server's address and the token, and jq the channel, from
# files the shell's own printf writes, readable by this user only.
quoted() {
    local value=${1//\\/\\\\}
    printf '"%s"' "${value//\"/\\\"}"
}
{
    printf 'url = %s\n' "$(quoted "${MATTERMOST_BASE_URL%/}/posts")"
    printf 'header = %s\n' "$(quoted "Authorization: Bearer $MATTERMOST_BOT_TOKEN")"
    printf 'header = "Content-Type: application/json"\n'
} > "$work/curl.conf"
printf '%s' "$MATTERMOST_BOT_CHANNEL_ID" > "$work/channel"

# Mattermost answers 201 to a post. curl's own messages stay silent: they
# could name the server.
if jq -c --rawfile channel "$work/channel" '{channel_id: $channel} + .' "$work/payload.json" \
    | curl -fs --max-time "${MATTERMOST_TIMEOUT:-30}" -X POST -K "$work/curl.conf" --data-binary @- > /dev/null 2>&1; then
    echo "Posted $subject to Langsys Logs"
else
    echo "::warning::Langsys Logs could not be sent $subject"
fi
