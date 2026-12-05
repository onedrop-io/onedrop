// A worktree's files arriving from the developer's computer (WT-003; docs/plans/worktrees.md, "Tunnel channels").
// tunnel.mjs hands a WebSocket opened with a `sync` ticket to syncSession(). The engine on the computer asks for the
// manifest (what sync put here before), then sends batches: renames, deletes and files, the files' contents following
// as binary messages back to back. Each file is written to a temporary file beside it and renamed into place, and its
// hash checked first. Only files sync put here (its record, ~/.onedrop/sync.json) are ever deleted or renamed, so the
// copy's own files (dependencies, its .env, .onedrop/) stay. Paths are relative to the app's folder, never absolute,
// never `..`, never under .git/, and never through a symlink out of the folder.
import { createHash, randomBytes } from 'node:crypto';
import {
    closeSync,
    fchmodSync,
    fsyncSync,
    lstatSync,
    mkdirSync,
    openSync,
    readFileSync,
    readdirSync,
    readlinkSync,
    realpathSync,
    renameSync,
    rmdirSync,
    symlinkSync,
    unlinkSync,
    writeFileSync,
    writeSync,
} from 'node:fs';
import { homedir } from 'node:os';
import path from 'node:path';

export const APP_DIR = process.env.ONEDROP_APP_DIR || '/workspace';
export const RECORD_FILE = `${process.env.HOME || homedir()}/.onedrop/sync.json`;

/** Most entries one batch may name; the engine sends larger changes in several. */
const MAX_BATCH_ENTRIES = 50_000;
const TEMP_MARK = '.onedrop-sync-';

/** The session receiving now; a new one replaces it, so two never write the record at once. */
let current = null;

/** A path the engine may name: relative, `/`-separated, no `..` or `.` parts, nothing under .git/. Null otherwise. */
export function cleanPath(value) {
    if (
        typeof value !== 'string' ||
        value === '' ||
        value.length > 4096 ||
        value.includes('\0') ||
        value.includes('\\')
    ) {
        return null;
    }

    if (value.startsWith('/')) {
        return null;
    }

    const parts = value.split('/');

    if (parts.some((part) => part === '' || part === '.' || part === '..')) {
        return null;
    }

    if (parts[0] === '.git') {
        return null;
    }

    return value;
}

function sha256(data) {
    return createHash('sha256').update(data).digest('hex');
}

function hashFile(file) {
    return sha256(readFileSync(file));
}

export function readRecord(recordFile = RECORD_FILE) {
    try {
        const record = JSON.parse(readFileSync(recordFile, 'utf8'));

        if (
            record &&
            typeof record.files === 'object' &&
            record.files !== null
        ) {
            return { files: record.files };
        }
    } catch {
        // None yet, or unreadable: nothing was put here that sync knows of.
    }

    return { files: {} };
}

function writeRecord(record, recordFile) {
    mkdirSync(path.dirname(recordFile), { recursive: true, mode: 0o700 });
    const temp = `${recordFile}.${randomBytes(4).toString('hex')}.tmp`;
    writeFileSync(temp, JSON.stringify({ version: 1, files: record.files }), {
        mode: 0o600,
    });
    renameSync(temp, recordFile);
}

/**
 * What's on disk now for each file in the record, so a file changed in the copy since (from its Shell) shows a
 * different hash and the engine sends the worktree's version again. Files gone from disk leave the record.
 */
export function manifest(root = APP_DIR, recordFile = RECORD_FILE) {
    const record = readRecord(recordFile);
    const files = {};
    let changed = false;

    for (const [relative, entry] of Object.entries(record.files)) {
        const file = path.join(root, relative);
        let stat;

        try {
            stat = lstatSync(file);
        } catch {
            delete record.files[relative];
            changed = true;
            continue;
        }

        let now = entry;

        if (stat.isSymbolicLink()) {
            const link = readlinkSync(file);

            if (entry.link !== link) {
                now = {
                    size: 0,
                    mtime: Math.round(stat.mtimeMs),
                    hash: sha256(link),
                    mode: stat.mode & 0o777,
                    link,
                };
            }
        } else if (!stat.isFile()) {
            delete record.files[relative];
            changed = true;
            continue;
        } else if (
            entry.link !== undefined ||
            stat.size !== entry.size ||
            Math.round(stat.mtimeMs) !== entry.mtime ||
            (stat.mode & 0o777) !== entry.mode
        ) {
            now = {
                size: stat.size,
                mtime: Math.round(stat.mtimeMs),
                hash: hashFile(file),
                mode: stat.mode & 0o777,
            };
        }

        if (now !== entry) {
            record.files[relative] = now;
            changed = true;
        }

        files[relative] = now;
    }

    if (changed) {
        writeRecord(record, recordFile);
    }

    return files;
}

/** Whether a real path is the app's folder or inside it. */
function within(realRoot, real) {
    return real === realRoot || real.startsWith(realRoot + path.sep);
}

/**
 * The directory a path's file goes in, made when missing, or an error message when it can't be (it would leave the
 * app's folder through a symlink, or a file is in the way). The deepest folder that exists is checked before any is
 * made, so a symlink in the way never gets a folder made at its target.
 */
function parentFor(realRoot, relative) {
    const parent = path.dirname(path.join(realRoot, relative));
    let existing = parent;

    while (true) {
        try {
            lstatSync(existing);
            break;
        } catch {
            existing = path.dirname(existing);
        }
    }

    let real;

    try {
        real = realpathSync(existing);
    } catch (error) {
        return `Couldn't reach the folder for ${relative}: ${error.code ?? error.message}`;
    }

    if (!within(realRoot, real)) {
        return `${relative} is outside the app's folder.`;
    }

    try {
        mkdirSync(parent, { recursive: true });
    } catch (error) {
        return `Couldn't make the folder for ${relative}: ${error.code ?? error.message}`;
    }

    if (!within(realRoot, realpathSync(parent))) {
        return `${relative} is outside the app's folder.`;
    }

    return null;
}

/** Whether an existing path's folder is inside the app's folder (a symlink made in the copy could point out). */
function parentInside(realRoot, relative) {
    try {
        return within(
            realRoot,
            realpathSync(path.dirname(path.join(realRoot, relative))),
        );
    } catch {
        return false;
    }
}

/** Remove empty folders above a removed file, up to the app's folder. */
function pruneEmpty(root, relative) {
    let dir = path.dirname(path.join(root, relative));

    while (dir !== root && dir.startsWith(root + path.sep)) {
        try {
            if (readdirSync(dir).length) {
                return;
            }

            rmdirSync(dir);
        } catch {
            return;
        }

        dir = path.dirname(dir);
    }
}

/** Check a batch before anything is written. Returns the batch's files (with where their bytes go) or an error. */
function validate(message, record) {
    const deletes = message.deletes ?? [];
    const renames = message.renames ?? [];
    const files = message.files ?? [];

    if (typeof message.id !== 'string' && typeof message.id !== 'number') {
        return { error: 'A batch needs an id.' };
    }

    if (
        !Array.isArray(deletes) ||
        !Array.isArray(renames) ||
        !Array.isArray(files)
    ) {
        return { error: 'deletes, renames and files must be lists.' };
    }

    if (deletes.length + renames.length + files.length > MAX_BATCH_ENTRIES) {
        return {
            error: `A batch may name at most ${MAX_BATCH_ENTRIES} paths.`,
        };
    }

    for (const item of deletes) {
        if (!cleanPath(item)) {
            return { error: `Refused path: ${JSON.stringify(item)}` };
        }
    }

    for (const item of renames) {
        if (
            !Array.isArray(item) ||
            item.length !== 2 ||
            !cleanPath(item[0]) ||
            !cleanPath(item[1])
        ) {
            return { error: `Refused rename: ${JSON.stringify(item)}` };
        }

        if (!record.files[item[0]]) {
            return {
                error: `${item[0]} wasn't sent by sync, so it can't be renamed.`,
            };
        }
    }

    const seen = new Set();
    const accepted = [];
    let bytes = 0;

    for (const file of files) {
        const relative = cleanPath(file?.path);

        if (!relative) {
            return { error: `Refused path: ${JSON.stringify(file?.path)}` };
        }

        if (seen.has(relative)) {
            return { error: `${relative} is in the batch twice.` };
        }

        seen.add(relative);

        const isLink = file.link !== undefined && file.link !== null;

        if (
            isLink &&
            (typeof file.link !== 'string' ||
                file.link === '' ||
                file.link.includes('\0'))
        ) {
            return { error: `Refused link for ${relative}.` };
        }

        const size = isLink ? 0 : file.size;

        if (!Number.isSafeInteger(size) || size < 0) {
            return { error: `Refused size for ${relative}.` };
        }

        if (
            typeof file.hash !== 'string' ||
            !/^[0-9a-f]{64}$/.test(file.hash)
        ) {
            return { error: `Refused hash for ${relative}.` };
        }

        const mode = Number.isInteger(file.mode) ? file.mode & 0o777 : 0o644;
        accepted.push({
            path: relative,
            size,
            hash: file.hash,
            mode,
            link: isLink ? file.link : undefined,
        });
        bytes += size;
    }

    return { deletes, renames, files: accepted, bytes };
}

/**
 * Receive one worktree's files over a WebSocket (tunnel.mjs's WebSocket: on('message'|'close'), sendJson, close).
 */
export function syncSession(
    ws,
    { root = APP_DIR, recordFile = RECORD_FILE } = {},
) {
    if (current) {
        current.close(1000, 'Replaced by a newer sync');
    }

    current = ws;

    const realRoot = (() => {
        try {
            return realpathSync(root);
        } catch {
            return null;
        }
    })();

    /** The batch receiving its files' bytes, if any. */
    let batch = null;
    /** Once something failed, nothing more is read from this connection. */
    let failed = false;

    /**
     * Say what went wrong and close: bytes still on their way belong to a batch that's gone, so the engine starts
     * again on a new connection from the manifest.
     */
    const fail = (message, id) => {
        cleanup();
        failed = true;
        ws.sendJson(
            id === undefined
                ? { type: 'error', message }
                : { type: 'error', id, message },
        );
        ws.close(1008, 'Sync failed');
    };

    const cleanup = () => {
        if (!batch) {
            return;
        }

        if (batch.fd !== null) {
            try {
                closeSync(batch.fd);
            } catch {}
        }

        for (const file of batch.files) {
            if (file.temp) {
                try {
                    unlinkSync(file.temp);
                } catch {}
            }
        }

        batch = null;
    };

    /** Make the next file's temporary file, skipping symlinks (which have no bytes). */
    const openNext = () => {
        while (batch.index < batch.files.length) {
            const file = batch.files[batch.index];
            const problem = parentFor(realRoot, file.path);

            if (problem) {
                return problem;
            }

            file.temp = path.join(
                path.dirname(path.join(realRoot, file.path)),
                `.${path.basename(file.path)}${TEMP_MARK}${randomBytes(4).toString('hex')}`,
            );

            if (file.link !== undefined) {
                symlinkSync(file.link, file.temp);

                if (sha256(file.link) !== file.hash) {
                    return `The link ${file.path} doesn't match its hash.`;
                }

                batch.index++;
                continue;
            }

            batch.fd = openSync(file.temp, 'wx', 0o600);
            batch.hasher = createHash('sha256');
            batch.written = 0;

            if (file.size === 0) {
                const problem = finishFile();

                if (problem) {
                    return problem;
                }

                continue;
            }

            return null;
        }

        return null;
    };

    const finishFile = () => {
        const file = batch.files[batch.index];
        fchmodSync(batch.fd, file.mode);
        fsyncSync(batch.fd);
        closeSync(batch.fd);
        batch.fd = null;

        if (batch.hasher.digest('hex') !== file.hash) {
            return `${file.path} doesn't match its hash.`;
        }

        batch.index++;

        return null;
    };

    /** Everything arrived: renames, deletes, then each file into place, then the record. */
    const apply = () => {
        const { record } = batch;

        for (const [from, to] of batch.renames) {
            const problem = parentInside(realRoot, from)
                ? parentFor(realRoot, to)
                : `${from} is outside the app's folder.`;

            if (problem) {
                return problem;
            }

            renameSync(path.join(realRoot, from), path.join(realRoot, to));
            record.files[to] = record.files[from];
            delete record.files[from];
            pruneEmpty(realRoot, from);
        }

        for (const relative of batch.deletes) {
            if (!record.files[relative]) {
                continue;
            }

            if (!parentInside(realRoot, relative)) {
                delete record.files[relative];
                continue;
            }

            try {
                unlinkSync(path.join(realRoot, relative));
            } catch (error) {
                if (error.code !== 'ENOENT') {
                    return `Couldn't delete ${relative}: ${error.code ?? error.message}`;
                }
            }

            delete record.files[relative];
            pruneEmpty(realRoot, relative);
        }

        for (const file of batch.files) {
            const target = path.join(realRoot, file.path);

            try {
                renameSync(file.temp, target);
            } catch (error) {
                return `Couldn't write ${file.path}: ${error.code ?? error.message}`;
            }

            file.temp = null;
            const stat = lstatSync(target);
            record.files[file.path] =
                file.link !== undefined
                    ? {
                          size: 0,
                          mtime: Math.round(stat.mtimeMs),
                          hash: file.hash,
                          mode: stat.mode & 0o777,
                          link: file.link,
                      }
                    : {
                          size: file.size,
                          mtime: Math.round(stat.mtimeMs),
                          hash: file.hash,
                          mode: file.mode,
                      };
        }

        writeRecord(record, recordFile);

        return null;
    };

    const done = () => {
        const id = batch.id;
        let problem;

        try {
            problem = apply();
        } catch (error) {
            problem = error.message;
        }

        if (problem) {
            // What was applied before the problem stays, and is recorded, so the next manifest says so.
            try {
                writeRecord(batch.record, recordFile);
            } catch {}

            return fail(problem, id);
        }

        const files = batch.files.length;
        batch = null;
        ws.sendJson({ type: 'applied', id, files });
    };

    const begin = (message) => {
        if (!realRoot) {
            return fail(
                `The app's folder (${root}) doesn't exist.`,
                message.id,
            );
        }

        const record = readRecord(recordFile);
        const checked = validate(message, record);

        if (checked.error) {
            return fail(checked.error, message.id);
        }

        batch = {
            id: message.id,
            record,
            ...checked,
            index: 0,
            fd: null,
            hasher: null,
            written: 0,
        };

        let problem;

        try {
            problem = openNext();
        } catch (error) {
            problem = error.message;
        }

        if (problem) {
            return fail(problem, message.id);
        }

        if (batch.index >= batch.files.length) {
            done();
        }
    };

    const receive = (data) => {
        let offset = 0;

        while (offset < data.length) {
            const file = batch.files[batch.index];
            const take = Math.min(
                file.size - batch.written,
                data.length - offset,
            );
            const chunk = data.subarray(offset, offset + take);
            writeSync(batch.fd, chunk);
            batch.hasher.update(chunk);
            batch.written += take;
            offset += take;

            if (batch.written === file.size) {
                let problem = finishFile();

                if (!problem) {
                    problem = openNext();
                }

                if (problem) {
                    return fail(problem, batch.id);
                }

                if (batch.index >= batch.files.length) {
                    if (offset < data.length) {
                        return fail(
                            'More bytes came than the batch named.',
                            batch.id,
                        );
                    }

                    return done();
                }
            }
        }
    };

    ws.on('message', (data, binary) => {
        if (failed) {
            return;
        }

        try {
            if (binary) {
                if (!batch) {
                    return fail('Bytes came with no batch to put them in.');
                }

                return receive(data);
            }

            let message;

            try {
                message = JSON.parse(data);
            } catch {
                return fail('Messages must be JSON.');
            }

            if (batch) {
                return fail(
                    'A batch is still waiting for its files.',
                    batch.id,
                );
            }

            if (message?.type === 'manifest') {
                return ws.sendJson({
                    type: 'manifest',
                    files: realRoot ? manifest(realRoot, recordFile) : {},
                });
            }

            if (message?.type === 'batch') {
                return begin(message);
            }

            fail(`Unknown message: ${JSON.stringify(message?.type)}`);
        } catch (error) {
            fail(error.message, batch?.id);
        }
    });

    ws.on('close', () => {
        cleanup();

        if (current === ws) {
            current = null;
        }
    });
}
