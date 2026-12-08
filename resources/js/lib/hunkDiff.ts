export type HunkDecision = 'pending' | 'accepted' | 'rejected';

export interface DiffSegment {
    kind: 'equal' | 'hunk';
    id: string;
    index: number; // 1-based hunk number when kind === 'hunk', 0 when 'equal'
    oldStart: number; // 1-based line number in original file
    oldEnd: number;
    newStart: number; // 1-based line number in modified file
    newEnd: number;
    lines: string[]; // used when kind === 'equal'
    removed: string[]; // used when kind === 'hunk'
    added: string[]; // used when kind === 'hunk'
}

function splitLines(text: string): string[] {
    if (text === '') return [];
    const normalized = text.replace(/\r\n/g, '\n');
    const parts = normalized.split('\n');
    if (parts.length > 0 && parts[parts.length - 1] === '') {
        parts.pop();
    }
    return parts;
}

/**
 * Computes line-level diff segments grouped into contiguous change blocks (hunks).
 * Uses trimmed prefix/suffix + Myers/LCS dynamic programming for accurate line alignment.
 */
export function computeDiffSegments(before: string, after: string): DiffSegment[] {
    const oldLines = splitLines(before);
    const newLines = splitLines(after);

    if (oldLines.length === 0 && newLines.length === 0) {
        return [];
    }

    // Fast path: brand new file -> 1 single hunk
    if (oldLines.length === 0) {
        return [
            {
                kind: 'hunk',
                id: 'hunk-1',
                index: 1,
                oldStart: 1,
                oldEnd: 0,
                newStart: 1,
                newEnd: newLines.length,
                lines: [],
                removed: [],
                added: newLines,
            },
        ];
    }

    // Fast path: deleted file -> 1 single hunk
    if (newLines.length === 0) {
        return [
            {
                kind: 'hunk',
                id: 'hunk-1',
                index: 1,
                oldStart: 1,
                oldEnd: oldLines.length,
                newStart: 1,
                newEnd: 0,
                lines: [],
                removed: oldLines,
                added: [],
            },
        ];
    }

    // Trim common prefix and suffix to keep LCS table small and fast
    let prefix = 0;
    while (
        prefix < oldLines.length &&
        prefix < newLines.length &&
        oldLines[prefix] === newLines[prefix]
    ) {
        prefix++;
    }

    let suffix = 0;
    while (
        suffix < oldLines.length - prefix &&
        suffix < newLines.length - prefix &&
        oldLines[oldLines.length - 1 - suffix] ===
            newLines[newLines.length - 1 - suffix]
    ) {
        suffix++;
    }

    const midOld = oldLines.slice(prefix, oldLines.length - suffix);
    const midNew = newLines.slice(prefix, newLines.length - suffix);

    type Op = { type: 'eq' | 'del' | 'add'; line: string };
    const ops: Op[] = [];

    for (let i = 0; i < prefix; i++) {
        ops.push({ type: 'eq', line: oldLines[i] });
    }

    const m = midOld.length;
    const n = midNew.length;

    if (m === 0) {
        for (const line of midNew) ops.push({ type: 'add', line });
    } else if (n === 0) {
        for (const line of midOld) ops.push({ type: 'del', line });
    } else if (m * n <= 2_500_000) {
        // Standard LCS DP for exact hunk boundaries
        const stride = n + 1;
        const dp = new Uint32Array((m + 1) * stride);
        for (let i = m - 1; i >= 0; i--) {
            const row = i * stride;
            const nextRow = (i + 1) * stride;
            for (let j = n - 1; j >= 0; j--) {
                if (midOld[i] === midNew[j]) {
                    dp[row + j] = dp[nextRow + j + 1] + 1;
                } else {
                    const down = dp[nextRow + j];
                    const right = dp[row + j + 1];
                    dp[row + j] = down >= right ? down : right;
                }
            }
        }
        let i = 0;
        let j = 0;
        while (i < m && j < n) {
            if (midOld[i] === midNew[j]) {
                ops.push({ type: 'eq', line: midOld[i] });
                i++;
                j++;
            } else if (dp[(i + 1) * stride + j] >= dp[i * stride + j + 1]) {
                ops.push({ type: 'del', line: midOld[i] });
                i++;
            } else {
                ops.push({ type: 'add', line: midNew[j] });
                j++;
            }
        }
        while (i < m) ops.push({ type: 'del', line: midOld[i++] });
        while (j < n) ops.push({ type: 'add', line: midNew[j++] });
    } else {
        // Fallback for extremely large files (>1500x1500 changed lines)
        for (const line of midOld) ops.push({ type: 'del', line });
        for (const line of midNew) ops.push({ type: 'add', line });
    }

    for (let i = oldLines.length - suffix; i < oldLines.length; i++) {
        ops.push({ type: 'eq', line: oldLines[i] });
    }

    // Group contiguous operations into equal / hunk segments
    const segments: DiffSegment[] = [];
    let oldLine = 1;
    let newLine = 1;
    let hunkSeq = 0;
    let idx = 0;

    while (idx < ops.length) {
        if (ops[idx].type === 'eq') {
            const eqStartOld = oldLine;
            const eqStartNew = newLine;
            const lines: string[] = [];
            while (idx < ops.length && ops[idx].type === 'eq') {
                lines.push(ops[idx].line);
                oldLine++;
                newLine++;
                idx++;
            }
            segments.push({
                kind: 'equal',
                id: `eq-${eqStartOld}-${eqStartNew}`,
                index: 0,
                oldStart: eqStartOld,
                oldEnd: oldLine - 1,
                newStart: eqStartNew,
                newEnd: newLine - 1,
                lines,
                removed: [],
                added: [],
            });
        } else {
            hunkSeq++;
            const hStartOld = oldLine;
            const hStartNew = newLine;
            const removed: string[] = [];
            const added: string[] = [];
            while (idx < ops.length && ops[idx].type !== 'eq') {
                if (ops[idx].type === 'del') {
                    removed.push(ops[idx].line);
                    oldLine++;
                } else {
                    added.push(ops[idx].line);
                    newLine++;
                }
                idx++;
            }
            segments.push({
                kind: 'hunk',
                id: `hunk-${hunkSeq}`,
                index: hunkSeq,
                oldStart: hStartOld,
                oldEnd: Math.max(hStartOld, oldLine - 1),
                newStart: hStartNew,
                newEnd: Math.max(hStartNew, newLine - 1),
                lines: [],
                removed,
                added,
            });
        }
    }

    return segments;
}

/**
 * Reconstructs the final file text based on per-hunk decisions.
 * Pending hunks default to `pendingDefault` ('accepted' when applying remaining, 'rejected' when keeping original).
 */
export function applyHunkDecisions(
    segments: DiffSegment[],
    decisions: Record<string, HunkDecision>,
    trailingNewline: boolean,
    pendingDefault: 'accepted' | 'rejected' = 'rejected',
): string {
    const out: string[] = [];
    for (const seg of segments) {
        if (seg.kind === 'equal') {
            out.push(...seg.lines);
        } else {
            const choice = decisions[seg.id] ?? 'pending';
            const resolved = choice === 'pending' ? pendingDefault : choice;
            if (resolved === 'accepted') {
                out.push(...seg.added);
            } else {
                out.push(...seg.removed);
            }
        }
    }
    if (out.length === 0) return '';
    return out.join('\n') + (trailingNewline ? '\n' : '');
}
