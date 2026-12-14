let dirtyFormRegistered = false;

function registerDirtyForm() {
    if (dirtyFormRegistered || !window.Alpine) {
        return;
    }

    dirtyFormRegistered = true;
    window.Alpine.data('dirtyForm', (state, confirmationMessage, recordPath) => ({
        state,
        original: null,
        initialized: false,
        removeSaveInterceptor: null,

        init() {
            this.original = this.snapshot();
            this.initialized = true;
            this.beforeUnload = this.beforeUnload.bind(this);
            this.confirmNavigation = this.confirmNavigation.bind(this);

            this.removeSaveInterceptor = this.$wire.interceptRequest('save', ({ onRedirect }) => {
                onRedirect(({ url }) => {
                    const destination = new URL(url, window.location.href);
                    const path = destination.pathname.slice(recordPath.length + 1);
                    if (destination.origin === window.location.origin && destination.pathname.startsWith(recordPath + '/') && /^[0-9a-f-]{36}$/i.test(path)) {
                        this.original = this.snapshot();
                        this.syncWarning();
                    }
                });
            });

            this.$watch('state', () => this.syncWarning(), { deep: true });
            window.addEventListener('beforeunload', this.beforeUnload);
            document.addEventListener('livewire:navigate', this.confirmNavigation);
            this.syncWarning();
        },

        destroy() {
            this.removeSaveInterceptor?.();
            window.removeEventListener('beforeunload', this.beforeUnload);
            document.removeEventListener('livewire:navigate', this.confirmNavigation);
        },

        snapshot() {
            return JSON.stringify(Object.fromEntries(
                Object.entries(this.state).map(([key, value]) => [key, value ?? '']),
            ));
        },

        isDirty() {
            return this.initialized && this.snapshot() !== this.original;
        },

        syncWarning() {
            this.$root.dataset.dirty = this.isDirty() ? 'true' : 'false';
        },

        beforeUnload(event) {
            if (this.isDirty()) {
                event.preventDefault();
                event.returnValue = '';
            }
        },

        confirmNavigation(event) {
            if (this.isDirty() && !window.confirm(confirmationMessage)) {
                event.preventDefault();
            }
        },
    }));
}

document.addEventListener('alpine:init', registerDirtyForm, { once: true });
registerDirtyForm();
