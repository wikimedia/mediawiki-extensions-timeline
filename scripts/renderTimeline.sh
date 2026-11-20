#!/bin/sh

# Render ./file into file.svg and file.map (or file.err with the error report).
# Parameters come from the environment, see includes/Timeline.php.

ET_PHP="${ET_PHP:-php}"
if [ -z "$ET_ARTICLEPATH" ]; then
	# Not possible/straightforward to use $ in parameter expansion
	ET_ARTICLEPATH='/$1'
fi

errorExit() {
	printf 'mw-msg:' 1>&2
	for arg in "$@"; do
		printf '\t%s' "$arg" 1>&2
	done
	printf '\n' 1>&2
	exit 1
}

# Prints the SVG size as "width height"
size=$("$ET_PHP" scripts/EasyTimeline.php "$ET_ARTICLEPATH" "${ET_FONTFILE:-FreeSans}")
# For an error in the timeline, the script writes file.err and its status is 0. Each other
# status is a failure of the script, which prints the details, or of PHP.
[ "$?" -ne 0 ] && errorExit timeline-error-internal

echo "$size"
