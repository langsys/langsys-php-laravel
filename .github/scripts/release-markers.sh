# How a commit's release markers are read (spec rule REL-2), as the Langsys
# API's deploy reads its own (deploy-server.sh in langsys, Step 2). Sourced by
# release-version.sh, which releases from them, and by announce-release.sh,
# whose failure notice leaves a merge that releases nothing alone. Reading a
# merge asks GitHub, with gh, in $GITHUB_REPOSITORY.

# A marker counts only on a directive line: a line of nothing but [...]
# markers and whitespace, so a marker named in a sentence is never read.
# Messages are read with carriage returns removed.
directive_lines() {
    tr -d '\r' | grep -E '^[[:space:]]*(\[[^]]+\][[:space:]]*)+$'
}

# What is read of a commit: its subject line as it is, since GitHub never
# wraps it, and below it the commit's text. GitHub writes a merge commit's
# body from the pull request's description hard-wrapped at 72 columns: a
# longer line loses its indentation and breaks at its spaces, so the notes'
# bullets would break, and a marker named in a sentence could land alone on a
# line and count. A merge's text is therefore its pull request's description,
# when GitHub lists a merged pull request whose merge_commit_sha is the
# commit, and the description equals the commit's body once every space,
# tab, carriage return and line feed is removed, the only characters the
# wrap changes. Otherwise the text is the body: a commit no pull request
# merged, a direct push among them, or one whose description was edited
# after the merge, for which neither text is the one merged as its author
# wrote it.
#
# A line of the text is a directive line only when the body holds the same
# line, leading and trailing whitespace aside, so a description's whitespace
# edited after the merge never makes one. The text therefore never holds a
# directive line its body lacks, so only a commit whose body holds one is
# looked up: any other gives the same markers either way.
#
# read_commit <commit> <edited> sets commit_subject, commit_body,
# commit_text and commit_source (where the text came from, for the log).
# <edited> says what a description edited after the merge gives: "fail" for
# HEAD, which states the release's intent, or "body" for an earlier merge,
# whose markers only suggest a bump. It returns 1 when GitHub could not be
# asked, which is not the same as listing no such pull request, and 2 for an
# edited description under "fail", with commit_source naming the pull request.
read_commit() {
    local message sha listed found number description
    message=$(git log -1 --format=%B "$1" | tr -d '\r')
    commit_subject=${message%%$'\n'*}
    commit_body=""
    case "$message" in
        *$'\n'*) commit_body=${message#*$'\n'} ;;
    esac
    commit_text=$commit_body
    commit_source="its message"
    [ -n "$(printf '%s\n' "$commit_body" | directive_lines)" ] || return 0

    sha=$(git rev-parse "$1^{commit}") || return 1
    listed=$(gh api --paginate "repos/$GITHUB_REPOSITORY/commits/$sha/pulls") || return 1
    found=$(printf '%s' "$listed" | jq -cn --arg sha "$sha" \
        'first(inputs[] | select(.merge_commit_sha == $sha and .merged_at != null)) | {number, body: (.body // "")}') \
        || return 1
    [ -n "$found" ] || return 0

    number=$(printf '%s' "$found" | jq -r .number) || return 1
    description=$(printf '%s' "$found" | jq -r .body | tr -d '\r') || return 1
    if [ "$(printf '%s' "$description" | tr -d ' \t\r\n')" = "$(printf '%s' "$commit_body" | tr -d ' \t\r\n')" ]; then
        commit_text=$description
        commit_source="pull request #$number's description"
        return 0
    fi
    commit_source="pull request #$number's description, edited after the merge"
    [ "$2" = body ] || return 2
    commit_source="its message, since $commit_source"
}

# The lines of text $1 that are directive lines body $2 holds too, leading
# and trailing whitespace aside; with "others" as $3, every other line of it.
held_lines() {
    HELD=$(printf '%s\n' "$2" | directive_lines) awk -v want="${3:-held}" '
        function trim(s) { sub(/^[[:space:]]+/, "", s); sub(/[[:space:]]+$/, "", s); return s }
        BEGIN { n = split(ENVIRON["HELD"], lines, "\n"); for (i = 1; i <= n; i++) if (trim(lines[i]) != "") held[trim(lines[i])] = 1 }
        { line = trim($0); if ((want == "held") == (line != "" && (line in held))) print }' <<< "$1"
}

# The directive lines of the commit read_commit read last: its subject's, and
# those of its text.
commit_directives() {
    printf '%s\n' "$commit_subject" | directive_lines
    held_lines "$commit_text" "$commit_body"
}

# A version a marker names: three numbers in digits, none starting with 0
# unless it is 0.
VERSION_NUMBER='(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)'

# The [version:X.Y.Z] markers in the lines read, each version once.
explicit_versions() {
    grep -oE "\[version:$VERSION_NUMBER\]" | sed -E 's/\[version:(.*)\]/\1/' | sort -u
}

# The version marker that decides, wherever each stands: an explicit version,
# then none, major, minor and patch. Empty when there is none.
bump_marker() {
    local lines explicit
    lines=$(cat)
    explicit=$(printf '%s\n' "$lines" | explicit_versions | head -1)
    if [ -n "$explicit" ]; then echo "explicit:$explicit"; return; fi
    printf '%s\n' "$lines" | grep -qF '[bump:none]'  && { echo none;  return; }
    printf '%s\n' "$lines" | grep -qF '[bump:major]' && { echo major; return; }
    printf '%s\n' "$lines" | grep -qF '[bump:minor]' && { echo minor; return; }
    printf '%s\n' "$lines" | grep -qF '[bump:patch]' && { echo patch; return; }
}

# A [version:...] or [bump:...] that is none of the markers above, in any
# letter case and with any spaces inside its brackets, such as
# [version:2.0.0-beta.1], [version:2.03.0], [bump:minro], [Bump:Minor] or
# [ bump:minor]: every version is a plain X.Y.Z.
unknown_markers() {
    grep -oiE '\[[[:space:]]*(version|bump)[[:space:]]*:[^]]*\]' | grep -vE "^\[version:$VERSION_NUMBER\]\$|^\[bump:(major|minor|patch|none)\]\$"
}

# vX.Y.Z tags only: v-last-svelte4-compat starts with v and is no version.
version_tags() {
    grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$'
}

# The highest of the versions given, as numbers, without its v.
highest() {
    sed 's/^v//' | sort -t. -k1,1n -k2,2n -k3,3n | tail -1
}

# Whether the commit at $1 withholds its release: [bump:none] decides among
# its own markers, and it carries no version tag, which would be released
# whatever its markers say. A commit whose text cannot be read as it was
# merged withholds nothing, so its failure is reported.
withholds_release() {
    [ -z "$(git tag --points-at "$1" | version_tags)" ] \
        && read_commit "$1" fail \
        && [ "$(commit_directives | bump_marker)" = none ]
}
