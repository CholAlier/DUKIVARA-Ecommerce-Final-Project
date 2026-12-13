# DUKIVARA — Context Hygiene Steering

Context window space is a shared, limited resource. Treat it like memory: spend it deliberately, reuse what's already loaded, and never copy in more than the task needs. The rules below keep reads targeted, outputs compact, and the conversation focused on the actual work.

## File Reads

1. Never read a file >500 lines in full. Check line count first (e.g., `read_code` signatures, a quick `wc -l`, or a targeted `grep`) and read only the line ranges you need.
2. Prefer `read_code` for code files — it returns signatures first and full bodies only for small files, so it self-limits on large files.
3. When you know the symbol, use a selector (`read_code` with `selector`) or `grep_search` to jump to the relevant lines instead of pulling the whole file.
4. Read in offsets/limits: pass `offset` and `limit` to `read_file` for specific sections, and only widen the range if the first slice is insufficient.
5. Don't re-read a file (or a range a sub-agent already returned) that's already in context. Trust the loaded content; re-read only when the file has changed on disk since.
6. For long logs or generated output, scan with `grep_search` first and read only matching ranges rather than opening the whole file.

## Terminal Output

7. Never dump large command output verbatim into chat. If a command returns many lines, summarize the result and quote only the specific lines that matter.
8. Prefer targeted commands that return exactly what's needed (e.g., `Select-String` with `-Pattern`, `git diff --stat`, `--grep`) over broad ones (`cat`, `Get-Content` with no limit) and post-filtering.
9. If a command must be broad, cap output (e.g., `| Select-Object -First 50`, `head -n`, `--max-count`) so the result stays small.
10. Treat execution logs as internal context — don't narrate them back to the user. Mention what was checked and the conclusion, not the raw transcript.

## Conversation Hygiene

11. Keep responses focused and proportional: simple questions get short answers; only complex, multi-step work gets a thorough write-up.
12. Don't restate the user's request or echo back their intent. Start from the substance.
13. Avoid filler acknowledgments and re-explaining decisions already agreed. Don't repeat file contents the user can already see.
14. When summarizing completed work, keep it to a few sentences unless the user asks for more. Reference file paths, not full file bodies.
15. Prefer delegating broad or repo-wide investigation to the `context-gatherer` sub-agent so the main context stays available for implementation.

## Reuse, Don't Reload

16. Reuse file content already in context — from earlier reads, sub-agent returns, or the session-start file tree — instead of re-reading.
17. Before reading a new file, check whether the answer is already available from the session-start snapshot, a prior tool result, or a steering/spec file in context.
18. Batch independent reads in parallel so a single round-trip gathers everything, avoiding repeated back-and-forth that re-loads the same files.
