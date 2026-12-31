const arrayValue = (value) => {
    try {
        const parsed = typeof value === 'string' ? JSON.parse(value) : value;
        return Array.isArray(parsed) ? parsed : [];
    } catch {
        return [];
    }
};

export const createMemoSelectionPersistence = () => ({
    storageKey: '',

    selectionStorage() {
        try {
            return this.$el?.ownerDocument?.defaultView?.sessionStorage || null;
        } catch {
            return null;
        }
    },

    isOnPage(id) {
        return Object.hasOwn(this.actions || this.destinations || {}, String(id));
    },

    canKeepSelection(id) {
        return this.isAvailable(id) || Boolean(this.storageKey && !this.isOnPage(id));
    },

    offPageIds() {
        return this.selected.filter((id) => !this.isOnPage(id));
    },

    restoreSelection(initial) {
        this.storageKey = this.$el.dataset.selectionKey || '';
        let selected = arrayValue(initial);
        if (this.storageKey && selected.length === 0 && this.$el.dataset.selectionRestored !== 'true') {
            try {
                selected = arrayValue(this.selectionStorage()?.getItem(this.storageKey));
            } catch {
                selected = [];
            }
        }
        this.selected = [...new Set(selected.map(String))]
            .filter((id) => /^[1-9]\d*$/.test(id) && this.canKeepSelection(id));
        this.$watch('selected', () => this.persistSelection());
        this.persistSelection();
    },

    persistSelection() {
        if (!this.storageKey) return;
        try {
            if (this.selected.length) this.selectionStorage()?.setItem(this.storageKey, JSON.stringify(this.selected));
            else this.clearStoredSelection();
        } catch {
            // Selection still works on the current page if browser storage is unavailable.
        }
    },

    clearStoredSelection() {
        if (!this.storageKey) return;
        try {
            this.selectionStorage()?.removeItem(this.storageKey);
        } catch {
            // Storage restrictions must not prevent a valid SDM action.
        }
    },

    clearSelection() {
        this.selected = [];
        this.clearStoredSelection();
    },
});
