# How a commit message's release markers are read (spec rule REL-2), as the
# Langsys API's deploy reads its own (deploy-server.sh in langsys, Step 2).
# Sourced by release-version.sh, which releases from them, and by
# announce-release.sh, whose failure notice leaves a merge that releases
# nothing alone.

# A marker counts only on a directive line: a line of nothing but [...]
# markers and whitespace, so a marker named in a sentence is never read.
# Messages are read with carriage returns removed.
directive_lines() {
    tr -d '\r' | grep -E '^[[:space:]]*(\[[^]]+\][[:space:]]*)+$'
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
# whatever its markers say.
withholds_release() {
    [ -z "$(git tag --points-at "$1" | version_tags)" ] \
        && [ "$(git log -1 --format=%B "$1" | directive_lines | bump_marker)" = none ]
}
