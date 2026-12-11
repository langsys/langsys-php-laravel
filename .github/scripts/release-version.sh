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
#                    the event file, is read as the merge's text
#   GITHUB_EVENT_PATH  the pull request's event file, for a dry run
#   GITHUB_REPOSITORY, GH_TOKEN  to ask GitHub which pull request merged a
#                    commit, and whether a re-run's tag has its release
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

[ -n "${GITHUB_REPOSITORY:-}" ] || fail "GITHUB_REPOSITORY is not set"

# HEAD's text (release-markers.sh), read once the run knows it releases
# something: head_text, head_body and head_directives. <edited> is what a
# description edited after the merge gives, as read_commit takes it. A pull
# request's merge is not made yet, so the dry run reads the description from
# the event file, never through an expression, as the merge's text, which is
# what the release reads of the merge as long as the description is not
# edited after it. The merge's subject will be the title followed by (#N),
# never a line of only markers. A directive line GitHub's wrap would split,
# one longer than 72 characters once its indentation is dropped, would reach
# the merge as two lines the description lacks, and the release would never
# read it.
read_head() {
    local long
    if [ "$DRY_RUN" = "true" ]; then
        [ -n "${GITHUB_EVENT_PATH:-}" ] || fail "GITHUB_EVENT_PATH is not set"
        head_text=$(jq -r '.pull_request.body // ""' "$GITHUB_EVENT_PATH") \
            || fail "The pull request's description could not be read"
        head_text=${head_text//$'\r'/}
        head_body=$head_text
        head_directives=$(printf '%s\n' "$head_text" | directive_lines)
        long=$(printf '%s\n' "$head_directives" | sed -E 's/^[[:space:]]+//; s/[[:space:]]+$//' | awk 'length($0) > 72' | head -1)
        [ -z "$long" ] || fail "The line of markers \"$long\" is longer than 72 characters, so GitHub's merge commit would hold it broken across lines and the release would never read it: put its markers on two lines"
        return
    fi
    read_commit "$head" "$1"
    case $? in
        1) fail "GitHub could not be asked which pull request merged HEAD, so its markers cannot be read: re-run once it answers" ;;
        2) fail "HEAD's text is $commit_source, and the merge commit holds it wrapped, so neither is the text as it was merged: put the description back as it was merged, then re-run" ;;
    esac
    [ "$commit_source" = "its message" ] || echo "HEAD's markers and notes are $commit_source"
    head_text=$commit_text
    head_body=$commit_body
    head_directives=$(commit_directives)
}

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

    # On Packagist the tags are the versions. A run releases only versions
    # above every tag, so a tag below the highest was pushed by hand, and its
    # re-run never publishes it: a GitHub release made now would be marked
    # the latest, above the highest version's.
    last=$(git tag | version_tags | highest)
    if above "$last" "$version"; then
        if ! err=$(gh api "repos/$GITHUB_REPOSITORY/releases/tags/v$version" 2>&1 > /dev/null); then
            case "$err" in
                *"HTTP 404"*) ;;
                *) fail "Whether v$version has its GitHub release could not be read: re-run once GitHub answers" ;;
            esac
            fail "v$version is below v$last, the highest version, and has no GitHub release: one made now would be marked the latest, so none is made"
        fi
    fi

    # Its markers no longer decide anything but whether Langsys Logs is
    # told, so a description edited since the merge is read as the merge
    # commit's text, as an earlier merge's is.
    read_head body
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

    # A re-run of an old merge's run, or a run GitHub started out of turn,
    # finds the last version on a commit HEAD does not reach. If that commit
    # descends from HEAD, HEAD's changes went out in that release, whatever its
    # markers say, so they are not read.
    if [ -n "$last" ] && ! git merge-base --is-ancestor "v$last" "$head"; then
        git merge-base --is-ancestor "$head" "v$last" \
            || fail "v$last, the last version, is on a commit this one does not reach and that does not descend from it, so releasing this one would publish other code under a newer version"
        releases_nothing "v$last already holds this commit's changes: nothing is released"
    fi

    read_head fail

    # The markers read for the version: HEAD's, or when HEAD holds none,
    # those of every commit since the last version, [bump:none] taken out,
    # since only HEAD withholds a release. HEAD's add none then; in a dry run
    # HEAD is the merge GitHub built, whose markers are the description's.
    check_markers "$head_directives"
    head_marker=$(printf '%s\n' "$head_directives" | bump_marker)
    marker=$head_marker
    if [ -z "$marker" ]; then
        range_directives=""
        for commit in $(git rev-list "$range"); do
            [ "$commit" != "$head" ] || continue
            read_commit "$commit" body \
                || fail "GitHub could not be asked which pull request merged $commit, so its markers cannot be read: re-run once it answers"
            [ "$commit_source" = "its message" ] || echo "The markers of $commit are $commit_source"
            range_directives="$range_directives$(commit_directives)"$'\n'
        done
        range_directives=$(printf '%s' "$range_directives" | sed 's/\[bump:none\]//g')
        check_markers "$range_directives"
        marker=$(printf '%s\n' "$range_directives" | bump_marker)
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

# The summary: with [deploy_summary] on a directive line of HEAD, HEAD's text
# without its directive lines, which for a merge is the pull request's
# description as it was written; otherwise, or when that leaves nothing, the
# subjects of the commits since the last version, newest first, merge commits
# left out, and with them release and marker subjects and every commit with
# [skip changelog] on a directive line. No commit listed is a merge, so none
# is a pull request's merge commit, and its whole message is what is read.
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
    summary=$(held_lines "$head_text" "$head_body" others | awk '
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
