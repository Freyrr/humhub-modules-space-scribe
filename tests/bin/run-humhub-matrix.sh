#!/bin/bash
# The non-regression matrix: the suites of the module on every version of
# HumHub it must work with, on both database engines. Run it before every
# release, and when a new version of HumHub comes out: add it to
# HUMHUB_VERSIONS.
#
# Usage, from the module root:
#   bash tests/bin/run-humhub-matrix.sh
#   HUMHUB_VERSIONS="1.19.6 1.20.0" DB_ENGINES=mariadb bash tests/bin/run-humhub-matrix.sh
#   MATRIX_JOBS=1 bash tests/bin/run-humhub-matrix.sh   # one after the other
#   MATRIX_NAME=mine bash tests/bin/run-humhub-matrix.sh   # beside another run
#
# HUMHUB_VERSIONS: tags of the image humhub/humhub. The default is the
#   oldest version module.json accepts, and the latest ones.
#
# MATRIX_JOBS (3) combinations run at the same time, each in its own
# containers (about 700 MB of memory each). A failed one does not stop the
# others: the summary lists them all, and the exit status is 1 if any
# failed. The logs are in tests/docker/matrix/ (ignored by git). MATRIX_NAME
# gives the containers and the logs a name of their own: two runs with the
# same name would remove each other's containers.
set -uo pipefail

cd "$(dirname "$0")/../.."
VERSIONS=(${HUMHUB_VERSIONS:-1.19.0 1.19.5 1.19.6})
ENGINES=(${DB_ENGINES:-mariadb mysql})
JOBS="${MATRIX_JOBS:-3}"
NAME="matrix${MATRIX_NAME:+-$MATRIX_NAME}"
LOGS="tests/docker/$NAME"
mkdir -p "$LOGS"

run() {
    local version="$1" engine="$2" log="$LOGS/$1-$2"
    echo running > "$log.status"
    # Unit and functional tests in one go; the containers are removed.
    HUMHUB_IMAGE="humhub/humhub:$version" DB_ENGINE="$engine" SCRIBE_TEST_NAME="space-scribe-$NAME-$version" \
        bash tests/bin/run-humhub-tests.sh > "$log.log" 2>&1
    echo $? > "$log.status"
}

for version in "${VERSIONS[@]}"; do
    for engine in "${ENGINES[@]}"; do
        while [ "$(jobs -rp | wc -l)" -ge "$JOBS" ]; do wait -n; done
        run "$version" "$engine" &
    done
done
wait

failed=0
for version in "${VERSIONS[@]}"; do
    for engine in "${ENGINES[@]}"; do
        log="$LOGS/$version-$engine"
        # The suites write in colour: the codes are taken out first.
        result="$(sed 's/\x1b\[[0-9;]*m//g' "$log.log" | grep -aE '^(OK|Tests:)' | tr '\n' ' ')"
        # Both suites must have run: a crash can hide behind a status 0.
        if [ "$(cat "$log.status")" = 0 ] && [[ "$result" == OK* ]] \
            && grep -aq 'unit.* Tests (' "$log.log" && grep -aq 'functional.* Tests (' "$log.log"; then
            echo "ok    HumHub $version $engine  $result"
        else
            echo "FAIL  HumHub $version $engine  $result (see $log.log)"
            failed=1
        fi
    done
done
exit "$failed"
