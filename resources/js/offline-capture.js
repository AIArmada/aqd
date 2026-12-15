const QUEUE_KEY = 'ipromise.captureQueue.v1';

function readQueue() {
    try {
        const parsed = JSON.parse(localStorage.getItem(QUEUE_KEY) ?? '[]');
        return Array.isArray(parsed) ? parsed : [];
    } catch {
        return [];
    }
}

function writeQueue(items) {
    localStorage.setItem(QUEUE_KEY, JSON.stringify(items));
}

async function postCapture(url, payload) {
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
    const response = await fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': token,
        },
        body: JSON.stringify(payload),
    });
    if (!response.ok) {
        throw new Error(`Capture sync failed (${response.status})`);
    }
    return response.json();
}

async function flushQueue(form) {
    const queue = readQueue();
    if (queue.length === 0) {
        return;
    }
    const remaining = [];
    let synced = 0;
    for (const item of queue) {
        try {
            await postCapture(item.url, item.payload);
            synced += 1;
        } catch {
            remaining.push(item);
        }
    }
    writeQueue(remaining);
    if (synced > 0 && remaining.length === 0) {
        window.location.reload();
    } else if (form) {
        const status = document.getElementById('offline-capture-status');
        if (status) {
            status.textContent = form.dataset.queuedMessage ?? '';
        }
    }
}

document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('offline-capture-form');
    if (!form) {
        return;
    }
    const status = document.getElementById('offline-capture-status');
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const payload = Object.fromEntries(new FormData(form).entries());
        delete payload._token;
        const url = form.dataset.url;
        if (!url) {
            return;
        }
        try {
            await postCapture(url, payload);
            form.reset();
            if (status) {
                status.textContent = form.dataset.savedMessage ?? '';
            }
        } catch {
            const queue = readQueue();
            queue.push({ url, payload });
            writeQueue(queue);
            form.reset();
            if (status) {
                status.textContent = form.dataset.queuedMessage ?? '';
            }
        }
    });
    const syncButton = document.getElementById('offline-capture-sync');
    syncButton?.addEventListener('click', () => flushQueue(form));
    window.addEventListener('online', () => flushQueue(form));
    flushQueue(form);
});
