const QUEUE_VERSION = 2;
const MAX_ITEMS = 20;
const MAX_PLAINTEXT_BYTES = 4096;
const KEY_PREFIX = 'ipromise.captureQueue.v2.';
const SALT_PREFIX = 'ipromise.captureSalt.v2.';
const LOCK_NAME = 'ipromise-capture-queue';
const encoder = new TextEncoder();
const decoder = new TextDecoder();

let derivedKey = null;
let derivedForScope = null;

function storageGet(key) {
    try {
        return localStorage.getItem(key);
    } catch {
        return null;
    }
}

function storageSet(key, value) {
    try {
        localStorage.setItem(key, value);
        return true;
    } catch {
        return false;
    }
}

function storageRemove(key) {
    try {
        localStorage.removeItem(key);
    } catch {
        // Storage may be unavailable; there is nothing safe to persist anyway.
    }
}

function supported() {
    return window.isSecureContext && !!window.crypto?.subtle;
}

function toBase64(bytes) {
    let binary = '';
    bytes.forEach((byte) => {
        binary += String.fromCharCode(byte);
    });
    return btoa(binary);
}

function fromBase64(value) {
    const binary = atob(value);
    const bytes = new Uint8Array(binary.length);
    for (let index = 0; index < binary.length; index += 1) {
        bytes[index] = binary.charCodeAt(index);
    }
    return bytes;
}

function newOperationId() {
    if (window.crypto?.randomUUID) {
        return window.crypto.randomUUID();
    }
    const bytes = window.crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = [...bytes].map((byte) => byte.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

async function saltForScope(scope) {
    const existing = storageGet(SALT_PREFIX + scope);
    if (existing) {
        return fromBase64(existing);
    }
    const salt = window.crypto.getRandomValues(new Uint8Array(16));
    if (!storageSet(SALT_PREFIX + scope, toBase64(salt))) {
        throw new Error('storage_unavailable');
    }
    return salt;
}

async function keyForPassphrase(passphrase, scope) {
    if (derivedKey && derivedForScope === scope) {
        return derivedKey;
    }
    const salt = await saltForScope(scope);
    const baseKey = await window.crypto.subtle.importKey('raw', encoder.encode(passphrase), 'PBKDF2', false, ['deriveKey']);
    derivedKey = await window.crypto.subtle.deriveKey(
        { name: 'PBKDF2', hash: 'SHA-256', salt, iterations: 210000 },
        baseKey,
        { name: 'AES-GCM', length: 256 },
        false,
        ['encrypt', 'decrypt'],
    );
    derivedForScope = scope;
    return derivedKey;
}

function forgetKey() {
    derivedKey = null;
    derivedForScope = null;
    const input = document.getElementById('offline-passphrase');
    if (input) {
        input.value = '';
    }
}

async function withLock(callback) {
    if (navigator.locks) {
        return navigator.locks.request(LOCK_NAME, { mode: 'exclusive' }, callback);
    }
    return callback();
}

function readQueue(scope) {
    const raw = storageGet(KEY_PREFIX + scope);
    if (!raw) {
        return { items: [], dropped: 0 };
    }
    try {
        const parsed = JSON.parse(raw);
        if (!Array.isArray(parsed)) {
            return { items: [], dropped: 1 };
        }
        const items = [];
        let dropped = 0;
        for (const entry of parsed) {
            if (entry && entry.v === QUEUE_VERSION && entry.scope === scope && typeof entry.opId === 'string' && typeof entry.iv === 'string' && typeof entry.ct === 'string') {
                items.push(entry);
            } else {
                dropped += 1;
            }
        }
        return { items, dropped };
    } catch {
        return { items: [], dropped: 1 };
    }
}

function writeQueue(scope, items) {
    return storageSet(KEY_PREFIX + scope, JSON.stringify(items));
}

async function encryptItem(scope, url, payload, passphrase, operationId) {
    const key = await keyForPassphrase(passphrase, scope);
    const record = { opId: operationId, url, payload, createdAt: new Date().toISOString() };
    const plaintext = JSON.stringify(record);
    if (encoder.encode(plaintext).byteLength > MAX_PLAINTEXT_BYTES) {
        throw new Error('payload_too_large');
    }
    const iv = window.crypto.getRandomValues(new Uint8Array(12));
    const ciphertext = await window.crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, encoder.encode(plaintext));
    return {
        v: QUEUE_VERSION,
        scope,
        opId: record.opId,
        createdAt: record.createdAt,
        attempts: 0,
        nextAttemptAt: 0,
        iv: toBase64(new Uint8Array(iv)),
        ct: toBase64(new Uint8Array(ciphertext)),
    };
}

async function decryptItem(item, passphrase, scope) {
    const key = await keyForPassphrase(passphrase, scope);
    const plaintext = await window.crypto.subtle.decrypt(
        { name: 'AES-GCM', iv: fromBase64(item.iv) },
        key,
        fromBase64(item.ct),
    );
    return JSON.parse(decoder.decode(plaintext));
}

function classifyStatus(status) {
    if (status === null || status === 408 || status === 429 || status >= 500) {
        return 'retryable';
    }
    return 'rejected';
}

async function postCapture(url, payload, operationId) {
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
    let response;
    try {
        response = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': token,
                'X-Submission-Key': operationId,
            },
            body: JSON.stringify(payload),
        });
    } catch (error) {
        return { ok: false, classification: 'retryable', status: null };
    }
    if (response.ok) {
        return { ok: true, classification: 'ok', status: response.status };
    }
    return { ok: false, classification: classifyStatus(response.status), status: response.status };
}

function setStatus(form, message) {
    const status = document.getElementById('offline-capture-status');
    if (status && message) {
        status.textContent = message;
    }
}

function updateCount(form, scope) {
    const countElement = document.getElementById('offline-queue-count');
    if (!countElement) {
        return;
    }
    const { items, dropped } = readQueue(scope);
    const template = form.dataset.countMessage ?? '';
    let text = template.replace(':count', String(items.length));
    if (dropped > 0) {
        text += ` ${form.dataset.droppedMessage ?? ''}`;
    }
    countElement.textContent = text;
}

async function renderReview(form, passphrase) {
    const scope = form.dataset.account;
    const list = document.getElementById('offline-queue-list');
    const syncButton = document.getElementById('offline-sync-btn');
    if (!list || !scope) {
        return;
    }
    list.replaceChildren();
    const { items } = readQueue(scope);
    let unlocked = 0;
    for (const item of items) {
        let record = null;
        let decodeFailed = false;
        try {
            record = await decryptItem(item, passphrase, scope);
            unlocked += 1;
        } catch {
            decodeFailed = true;
        }
        const row = document.createElement('div');
        row.className = 'flex flex-wrap items-center justify-between gap-3 rounded-xl bg-zinc-50 px-4 py-3 text-sm dark:bg-zinc-900';
        const label = document.createElement('span');
        if (decodeFailed) {
            label.textContent = form.dataset.decodeFailedMessage ?? '';
        } else if (item.failed) {
            label.textContent = `${form.dataset.failedPrefix ?? ''} (${item.failed.status ?? '?'})`;
        } else {
            const payload = record.payload ?? {};
            const bits = [payload.occurredOn, payload.amount, payload.currency, payload.description].filter(Boolean);
            label.textContent = bits.join(' · ') || record.opId;
        }
        const discard = document.createElement('button');
        discard.type = 'button';
        discard.className = 'text-xs font-semibold text-red-700 hover:underline';
        discard.textContent = form.dataset.discardMessage ?? 'Discard';
        discard.addEventListener('click', async () => {
            await withLock(async () => {
                const current = readQueue(scope).items.filter((entry) => entry.opId !== item.opId);
                writeQueue(scope, current);
            });
            await renderReview(form, passphrase);
            updateCount(form, scope);
        });
        row.append(label, discard);
        list.append(row);
    }
    if (syncButton) {
        syncButton.disabled = unlocked === 0;
    }
}

async function syncReviewed(form, passphrase) {
    const scope = form.dataset.account;
    const { items } = readQueue(scope);
    const remaining = new Map(items.map((item) => [item.opId, item]));
    for (const item of items) {
        if (item.failed || (item.nextAttemptAt && item.nextAttemptAt > Date.now())) {
            continue;
        }
        let record;
        try {
            record = await decryptItem(item, passphrase, scope);
        } catch {
            continue;
        }
        const result = await postCapture(record.url, record.payload, record.opId);
        if (result.ok) {
            remaining.delete(item.opId);
        } else if (result.classification === 'rejected') {
            remaining.set(item.opId, { ...item, failed: { status: result.status, at: new Date().toISOString() } });
        } else {
            const attempts = (item.attempts ?? 0) + 1;
            const backoff = Math.min(2 ** attempts * 30000, 900000);
            remaining.set(item.opId, { ...item, attempts, nextAttemptAt: Date.now() + backoff });
        }
    }
    await withLock(async () => {
        const latest = readQueue(scope).items;
        const merged = latest.filter((entry) => remaining.has(entry.opId)).map((entry) => remaining.get(entry.opId));
        for (const entry of remaining.values()) {
            if (!merged.some((existing) => existing.opId === entry.opId)) {
                merged.push(entry);
            }
        }
        writeQueue(scope, merged.slice(0, MAX_ITEMS));
    });
    forgetKey();
    await renderReview(form, passphrase).catch(() => {});
    updateCount(form, scope);
    setStatus(form, form.dataset.savedMessage ?? '');
}

document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('offline-capture-form');
    if (!form) {
        return;
    }
    const scope = form.dataset.account;
    const available = supported() && scope;
    const passphraseInput = document.getElementById('offline-passphrase');
    const reviewButton = document.getElementById('offline-review-btn');
    const syncButton = document.getElementById('offline-sync-btn');
    const clearButton = document.getElementById('offline-clear-btn');
    if (!available) {
        reviewButton?.setAttribute('disabled', '');
        syncButton?.setAttribute('disabled', '');
        setStatus(form, form.dataset.unavailableMessage ?? '');
        return;
    }

    updateCount(form, scope);

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const payload = Object.fromEntries(new FormData(form).entries());
        delete payload._token;
        delete payload.offlinePassphrase;
        const url = form.dataset.url;
        if (!url) {
            return;
        }
        const operationId = newOperationId();
        const direct = await postCapture(url, payload, operationId);
        if (direct.ok) {
            form.reset();
            setStatus(form, form.dataset.savedMessage ?? '');
            return;
        }
        if (direct.classification === 'rejected') {
            setStatus(form, `${form.dataset.rejectedMessage ?? ''} (${direct.status ?? '?'})`);
            return;
        }
        const passphrase = passphraseInput?.value ?? '';
        if (passphrase.length < 10) {
            setStatus(form, form.dataset.passphraseMessage ?? '');
            return;
        }
        try {
            const envelope = await encryptItem(scope, url, { ...payload }, passphrase, operationId);
            let stored = false;
            await withLock(async () => {
                const { items } = readQueue(scope);
                if (items.some((entry) => entry.opId === operationId)) {
                    stored = true;
                    return;
                }
                if (items.length >= MAX_ITEMS) {
                    return;
                }
                stored = writeQueue(scope, [...items, envelope]);
            });
            if (!stored) {
                setStatus(form, readQueue(scope).items.length >= MAX_ITEMS ? (form.dataset.queueFullMessage ?? '') : (form.dataset.unavailableMessage ?? ''));
                return;
            }
        } catch (error) {
            setStatus(form, error?.message === 'payload_too_large' ? (form.dataset.tooLargeMessage ?? '') : (form.dataset.unavailableMessage ?? ''));
            return;
        }
        form.reset();
        forgetKey();
        updateCount(form, scope);
        setStatus(form, form.dataset.queuedMessage ?? '');
    });

    reviewButton?.addEventListener('click', async () => {
        const passphrase = passphraseInput?.value ?? '';
        if (passphrase.length < 10) {
            setStatus(form, form.dataset.passphraseMessage ?? '');
            return;
        }
        try {
            await renderReview(form, passphrase);
        } catch {
            setStatus(form, form.dataset.decodeFailedMessage ?? '');
        }
    });

    syncButton?.addEventListener('click', async () => {
        const passphrase = passphraseInput?.value ?? '';
        if (passphrase.length < 10) {
            setStatus(form, form.dataset.passphraseMessage ?? '');
            return;
        }
        await syncReviewed(form, passphrase);
        if (passphraseInput) {
            passphraseInput.value = '';
        }
        window.location.reload();
    });

    clearButton?.addEventListener('click', async () => {
        await withLock(async () => {
            storageRemove(KEY_PREFIX + scope);
            storageRemove(SALT_PREFIX + scope);
        });
        forgetKey();
        updateCount(form, scope);
        await renderReview(form, 'xxxxxxxxxxxx').catch(() => {});
        setStatus(form, form.dataset.clearedMessage ?? '');
    });

    window.addEventListener('storage', (event) => {
        if (event.key === KEY_PREFIX + scope) {
            updateCount(form, scope);
        }
    });
    window.addEventListener('online', () => {
        updateCount(form, scope);
        setStatus(form, form.dataset.queuedMessage ?? '');
    });
});
