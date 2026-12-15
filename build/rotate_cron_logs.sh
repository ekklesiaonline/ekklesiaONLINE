#!/usr/bin/env bash
set -euo pipefail

DRY_RUN=0
for arg in "$@"; do
    case "$arg" in
        --dry-run) DRY_RUN=1 ;;
        -h|--help)
            cat <<'EOF'
Usage:
  bash build/rotate_cron_logs.sh [--dry-run]

Environment:
  KEEP_LINES          Number of trailing lines to keep in *_cron.log and backup-cron.log (default: 2000)
  LOG_RETENTION_DAYS  Age in days after which daily log-*.log and monitoring-*.log files are pruned (default: 90)
  LOG_DIR             Override log directory (default: <repo>/writable/logs)
EOF
            exit 0
            ;;
        *)
            echo "ERROR: Unknown argument: $arg" >&2
            exit 1
            ;;
    esac
done

ROOT_DIR="$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)"
LOG_DIR="${LOG_DIR:-$ROOT_DIR/writable/logs}"
KEEP_LINES="${KEEP_LINES:-2000}"
LOG_RETENTION_DAYS="${LOG_RETENTION_DAYS:-90}"

[[ "$KEEP_LINES" =~ ^[0-9]+$ ]] && [ "$KEEP_LINES" -gt 0 ] || { echo "KEEP_LINES must be a positive integer" >&2; exit 1; }
[[ "$LOG_RETENTION_DAYS" =~ ^[0-9]+$ ]] && [ "$LOG_RETENTION_DAYS" -gt 0 ] || { echo "LOG_RETENTION_DAYS must be a positive integer" >&2; exit 1; }

if [ ! -d "$LOG_DIR" ]; then
    echo "Log directory not found: $LOG_DIR"
    exit 0
fi

trimmed=0
pruned=0

shopt -s nullglob
for log_file in "$LOG_DIR"/*_cron.log "$LOG_DIR"/backup-cron.log; do
    [ -f "$log_file" ] || continue
    line_count="$(wc -l < "$log_file" | tr -d ' ')"
    if [ "$line_count" -gt "$KEEP_LINES" ]; then
        if [ "$DRY_RUN" -eq 1 ]; then
            echo "DRY-RUN: would trim $log_file ($line_count -> $KEEP_LINES lines)"
        else
            tmp_file="$(mktemp "$LOG_DIR/.rotate-tmp.XXXXXX")"
            tail -n "$KEEP_LINES" "$log_file" > "$tmp_file"
            # Copy-truncate preserves open file descriptors for active cron redirections.
            cat "$tmp_file" > "$log_file"
            rm -f "$tmp_file"
            echo "Trimmed $log_file ($line_count -> $KEEP_LINES lines)"
        fi
        trimmed=$((trimmed + 1))
    fi
done
shopt -u nullglob

while IFS= read -r old_log; do
    [ -n "$old_log" ] || continue
    if [ "$DRY_RUN" -eq 1 ]; then
        echo "DRY-RUN: would prune old daily log $old_log"
    else
        rm -f "$old_log"
        echo "Pruned old daily log $old_log"
    fi
    pruned=$((pruned + 1))
done < <(find "$LOG_DIR" -maxdepth 1 -type f \( -name 'log-*.log' -o -name 'monitoring-*.log' \) -mtime +"$LOG_RETENTION_DAYS")

echo "Cron log rotation complete (trimmed=$trimmed, pruned=$pruned, dry_run=$DRY_RUN)."
