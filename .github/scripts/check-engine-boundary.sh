#!/usr/bin/env bash
#
# Fails when shipped Lite code (src/, templates/ and the root PHP files) names an
# engine class outside the engine's public surface.
#
# Lite consumes the engine only through its public API: the `Api\` facades and
# views, the `Package` entry point, and the value objects listed below (status,
# type and error code constants the facades take and return). Everything else in
# the engine is internal and may change in any engine release, and at runtime the
# highest engine version among the active plugins is the one that loads.
#
# Tests are not checked: the suite installs the engine schema and reads engine
# state to assert on it.
#
# Run from anywhere: composer lint:engine-boundary

set -euo pipefail

cd "$( dirname "${BASH_SOURCE[0]}" )/../.."

# Engine names Lite may use, relative to the engine namespace.
allowed='^(Package|Api(\\[A-Za-z0-9_]+)+|Core\\Entity\\(ContractStatus|CycleStatus|PlanStatus|SnapshotType)|Core\\Support\\ValidationErrorCode)$'

status=0
while IFS= read -r match; do
	[ -n "$match" ] || continue
	# Each match is file:line:SubscriptionsEngine\Some\Class.
	name="${match#*:*:SubscriptionsEngine\\}"
	if ! [[ "$name" =~ $allowed ]]; then
		echo "${match%%:SubscriptionsEngine*}: SubscriptionsEngine\\$name is not part of the engine's public API."
		status=1
	fi
done < <( grep -rnoE 'SubscriptionsEngine(\\[A-Za-z0-9_]+)+' --include='*.php' src templates ./*.php || true )

if [ "$status" -ne 0 ]; then
	echo
	echo "Use the engine's Api\\ facades instead. If no facade covers the need, that is a change to propose to the engine, not a reason to call its internals."
	exit 1
fi

echo 'Engine boundary: shipped code uses the public engine API only.'
