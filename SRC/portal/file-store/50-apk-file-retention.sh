#!/bin/sh
# Storage-Portal — the file store's RETENTION (/api/files/), started by nginx's
# /docker-entrypoint.d before nginx, as a background loop in this container
# (no sidecar: the volume is only mounted here).
#
#   APK_FILES_RETENTION_HOURS   default 24; 0 = keep forever (no loop at all).
#                               Decimals work (0.5 = 30 min); the age is mtime.
#   APK_FILES_SWEEP_SECONDS     how often to look, default 600.
#
# WHAT IT DELETES: regular files under the RETAINED prefixes (today
# sample_conversion/, voice_synth/, singer/ and youtube_audio/, the same names as nginx.conf's allow-list) whose mtime is
# older than the retention, then the job folders that leaves empty. A job's
# files are a hand-off between the convert page and the worker, not an archive:
# a day is ample for the page to fetch its result. Nothing outside those
# prefixes, and never the volume root or its `.tmp` staging dir, is touched.
# NEVER ifc/ OR bcf/: those are the model archive (immutable versions of each
# project's IFC model and its BCF issues), kept until someone deletes them by
# hand. Do not add them to `prefixes` (portal-routes.sh checks they survive).
set -eu
root=/srv/apk-files
prefixes="sample_conversion voice_synth singer youtube_audio"
hours="${APK_FILES_RETENTION_HOURS:-24}"
every="${APK_FILES_SWEEP_SECONDS:-600}"

minutes="$(awk -v h="$hours" 'BEGIN { if (h !~ /^[0-9]+(\.[0-9]+)?$/) { print "bad"; exit } m = int(h * 60 + 0.5); print m }')"
case "$minutes" in
    bad) echo "50-apk-file-retention.sh: APK_FILES_RETENTION_HOURS=$hours is not a number of hours; keeping files" >&2; exit 0 ;;
    0)   echo "50-apk-file-retention.sh: retention off (APK_FILES_RETENTION_HOURS=$hours): files are kept forever"; exit 0 ;;
esac
case "$every" in ''|*[!0-9]*|0) every=600 ;; esac

sweep() {
    for p in $prefixes; do
        [ -d "$root/$p" ] || continue
        find "$root/$p" -type f -mmin +"$((minutes - 1))" -exec rm -f {} + 2>/dev/null || true
        find "$root/$p" -mindepth 1 -type d -empty -exec rmdir {} + 2>/dev/null || true
    done
}

# `-mmin +N` is "more than N whole minutes", so N = retention - 1 deletes at the
# retention, not a minute after it. Detached from nginx's start: the loop's
# output goes to the container log, it never blocks the entrypoint.
( while :; do sweep; sleep "$every"; done ) </dev/null &
echo "50-apk-file-retention.sh: deleting files under $prefixes older than ${hours} h (${minutes} min), checked every ${every} s"
