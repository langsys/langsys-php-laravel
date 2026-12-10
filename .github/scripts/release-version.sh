#!/usr/bin/env bash
# Work out what the commit at HEAD releases (spec rule REL-2): its version,
# its summary, and whether Langsys Logs hears of it. The markers and the
# summary are the Langsys API's deploy's (deploy-server.sh in langsys, Steps 2
# and 19), so one set of markers works on every merge, whichever repository
# it lands in; release-markers.sh reads them.
#
# Environment:
#   NOTES_FILE       where the summary is written (required)
#   GITHUB_OUTPUT    where the step's outputs go: version (2.0.0, or empty
#                    when nothing is released), tag (v2.0.0), rerun ("true"
#                    when HEAD already carries its tag) and notify
#   DRY_RUN          "true" on a pull request: HEAD is the merge GitHub built
#                    for it, and the pull request's description, read from
#                    the event file, is read as the merge's body
#   GITHUB_EVENT_PATH  the pull request's event file, for a dry run
#   RELEASE_ON_MERGE   a file only release on merge has, read at the last
#                    version's commit (.github/scripts/release-version.sh)
#
# It changes nothing: the workflow tags, releases and announces from what it
# writes. A version that cannot be released fails the run, before anything is
# published.
set -u -o pipefail
DRY_RUN=${DRY_RUN:-false}
RELEASE_ON_MERGE=${RELEASE_ON_MERGE:-.github/scripts/release-version.sh}
. "$(dirname "${BASH_SOURCE[0]}")/release-markers.sh"

fail() {
    echo "::error::$1"
    exit 1
}

[ -n "${NOTES_FILE:-}" ] || fail "NOTES_FILE is not set"
head=$(git rev-parse --verify -q 'HEAD^{commit}') || fail "HEAD is not a commit"

output() {
    if [ -n "${GITHUB_OUTPUT:-}" ]; then
        printf '%s=%s\n' "$1" "$2" >> "$GITHUB_OUTPUT"
    fi
}

releases_nothing() {
    echo "$1"
    output version ""
    output tag ""
    output rerun false
    output notify false
    : > "$NOTES_FILE"
    exit 0
}

# HEAD's message. A pull request's merge is not made yet: GitHub merges with
# the description as the body, so the dry run reads the description from the
# event file as that body, never through an expression.
if [ "$DRY_RUN" = "true" ]; then
    [ -n "${GITHUB_EVENT_PATH:-}" ] || fail "GITHUB_EVENT_PATH is not set"
    head_body=$(jq -r '.pull_request.body // ""' "$GITHUB_EVENT_PATH") \
        || fail "The pull request's description could not be read"
    head_message="Merge pull request"$'\n\n'"$head_body"
else
    head_message=$(git log -1 --format=%B "$head")
    head_body=$(git log -1 --format=%b "$head")
fi
head_body=${head_body//$'\r'/}
head_directives=$(printf '%s\n' "$head_message" | directive_lines)

# A marker on a directive line read for the version that is none of the
# version markers fails the run, where the deploy would release a patch, and
# so do two different versions, where the deploy takes the first.
check_markers() {
    local unknown versions
    unknown=$(printf '%s\n' "$1" | unknown_markers | head -1)
    [ -z "$unknown" ] || fail "$unknown is no release marker: the version markers are [version:X.Y.Z], [bump:major], [bump:minor], [bump:patch] and [bump:none]"
    versions=$(printf '%s\n' "$1" | explicit_versions)
    [ "$(printf '%s\n' "$versions" | grep -c .)" -le 1 ] \
        || fail "The markers name more than one version ($(printf '%s\n' "$versions" | paste -sd ' ' -)): one [version:X.Y.Z] decides, and one on HEAD settles it"
}

# Whether version $1 is above version $2.
above() {
    local a b i
    IFS=. read -r -a a <<< "$1"
    IFS=. read -r -a b <<< "$2"
    for i in 0 1 2; do
        [ "$((10#${a[$i]}))" -gt "$((10#${b[$i]}))" ] && return 0
        [ "$((10#${a[$i]}))" -lt "$((10#${b[$i]}))" ] && return 1
    done
    return 1
}

# The highest vX.Y.Z tag reachable from $1 that is not on $1 itself.
last_before() {
    git tag --merged "$1" | version_tags | while read -r tag; do
        [ "$(git rev-parse "$tag^{commit}")" = "$1" ] || echo "$tag"
    done | highest
}

# A HEAD that already carries a version tag is that version, whatever its
# markers say: its run was re-run, and a second version of one commit would
# reach every app as an upgrade.
own=$(git tag --points-at "$head" | version_tags | highest)
rerun=false
if [ -n "$own" ]; then
    version=$own
    rerun=true
    base=$(last_before "$head")
    echo "HEAD already carries v$version: its run releases v$version again"
else
    # The last version: the highest vX.Y.Z tag in the repository. On
    # Packagist the tags are the versions, so a new one exceeds every version
    # Packagist lists.
    last=$(git tag | version_tags | highest)
    if [ -n "$last" ]; then
        range="v$last..$head"
    else
        range=$head
    fi

    # The markers read for the version: HEAD's, or when HEAD holds none,
    # those of every commit since the last version, [bump:none] taken out,
    # since only HEAD withholds a release.
    check_markers "$head_directives"
    head_marker=$(printf '%s\n' "$head_directives" | bump_marker)
    marker=$head_marker
    if [ -z "$marker" ]; then
        range_directives=$(git log --format=%B "$range" | directive_lines | sed 's/\[bump:none\]//g')
        check_markers "$range_directives"
        marker=$(printf '%s\n' "$range_directives" | bump_marker)
    fi

    # A re-run of an old merge's run, or a run GitHub started out of turn,
    # finds the last version on a commit HEAD does not reach. If that commit
    # descends from HEAD, HEAD's changes went out in that release.
    if [ -n "$last" ] && ! git merge-base --is-ancestor "v$last" "$head"; then
        git merge-base --is-ancestor "$head" "v$last" \
            || fail "v$last, the last version, is on a commit this one does not reach and that does not descend from it, so releasing this one would publish other code under a newer version"
        releases_nothing "v$last already holds this commit's changes: nothing is released"
    fi

    # Until the last version was released by this workflow, every push names
    # what it releases on HEAD, its own markers and never an earlier
    # commit's: main may hold changes past the last tag, which a computed
    # version would hand to every app on the old major, and the push that
    # adds the workflow is not the only one that reaches them, since its run
    # may fail or it may hold with [bump:none]. A repository with no version
    # tag is held the same way, so its first version is chosen, never
    # computed.
    if [ -z "$last" ]; then
        case "$head_marker" in
            none|explicit:*) ;;
            *) fail "No version is tagged yet, so until the first release every push names its version in its HEAD's own message, on a line of nothing but markers: [version:X.Y.Z], or [bump:none] to release nothing yet" ;;
        esac
    elif ! git cat-file -e "v$last^{commit}:$RELEASE_ON_MERGE" 2> /dev/null; then
        case "$head_marker" in
            none|explicit:*) ;;
            *) fail "v$last was not released on a merge, so until this workflow's first release every push names its version in its HEAD's own message, on a line of nothing but markers: [version:X.Y.Z] for the version main's changes since v$last need, or [bump:none] to release nothing yet" ;;
        esac
    fi

    [ -n "$marker" ] || marker=patch
    IFS=. read -r major minor patch <<< "${last:-0.0.0}"
    case "$marker" in
        explicit:*) version=${marker#explicit:} ;;
        none) releases_nothing "[bump:none] on HEAD: nothing is released" ;;
        major) version="$((major + 1)).0.0" ;;
        minor) version="$major.$((minor + 1)).0" ;;
        patch) version="$major.$minor.$((patch + 1))" ;;
    esac

    if [ -n "$last" ]; then
        above "$version" "$last" || fail "v$version is not above v$last, the last version"
    fi
    base=$last
fi

# The summary: with [deploy_summary] on a directive line of HEAD, HEAD's body
# without its directive lines, which is the pull request's description;
# otherwise, or when that leaves nothing, the subjects of the commits since
# the last version, newest first, merge commits left out, and with them
# release and marker subjects and every commit with [skip changelog] on a
# directive line.
list_subjects() {
    local listed=0 commit subject
    while [ "$listed" -lt 15 ] && read -r commit; do
        git log -1 --format=%B "$commit" | directive_lines | grep -qF '[skip changelog]' && continue
        subject=$(git log -1 --format=%s "$commit")
        case "$subject" in
            "Release v"*|"[bump:"*|"[version:"*) continue ;;
        esac
        printf -- '- %s\n' "$subject"
        listed=$((listed + 1))
    done
    cat > /dev/null
}

summary=""
if printf '%s\n' "$head_directives" | grep -qF '[deploy_summary]'; then
    summary=$(printf '%s\n' "$head_body" | grep -vE '^[[:space:]]*(\[[^][]+\][[:space:]]*)+$' | awk '
        { line[NR] = $0 }
        END {
            first = 1; while (first <= NR && line[first] ~ /^[[:space:]]*$/) first++
            last = NR; while (last >= first && line[last] ~ /^[[:space:]]*$/) last--
            for (i = first; i <= last; i++) print line[i]
        }')
fi
if [ -z "$(printf '%s' "$summary" | tr -d '[:space:]')" ]; then
    if [ -n "${base:-}" ]; then
        since="v$base..$head"
    else
        since=$head
    fi
    summary=$(git log --no-merges --format=%H "$since" | list_subjects)
fi
printf '%s\n' "$summary" > "$NOTES_FILE"

# Langsys Logs hears of every release unless HEAD says otherwise: markers on
# earlier commits never silence one.
notify=true
if printf '%s\n' "$head_directives" | grep -qF '[skip notification]' \
    && ! printf '%s\n' "$head_directives" | grep -qF '[notify]'; then
    notify=false
fi

output version "$version"
output tag "v$version"
output rerun "$rerun"
output notify "$notify"

if [ "$DRY_RUN" = "true" ]; then
    echo "Merging this pull request releases v$version${base:+ (last version v$base)}."
else
    echo "Releasing v$version${base:+ (last version v$base)}."
fi
[ "$notify" = true ] || echo "[skip notification] on HEAD: Langsys Logs is not told."
echo "Its summary:"
# A summary line starting with :: is not a workflow command while it prints.
token=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')
echo "::stop-commands::$token"
cat "$NOTES_FILE"
echo "::$token::"
