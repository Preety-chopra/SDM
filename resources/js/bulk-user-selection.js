import { createMemoSelectionPersistence } from './memo-selection-persistence.js';

export function createBulkUserSelection() {
    return {
        ...createMemoSelectionPersistence(),
        selected: [],
        pageIds: [],
        enabledIds: [],
        scope: null,
        submitting: false,

        init() {
            this.pageIds = JSON.parse(this.$el.dataset.pageIds || '[]');
            this.enabledIds = JSON.parse(this.$el.dataset.enabledIds || '[]');
            this.restoreSelection(this.$el.dataset.selected);
        },

        isOnPage(id) {
            return this.pageIds.includes(String(id));
        },

        isAvailable(id) {
            return this.enabledIds.includes(String(id));
        },

        get allPageSelected() {
            return this.enabledIds.length > 0 && this.enabledIds.every(id => this.selected.includes(id));
        },

        get partiallyPageSelected() {
            return !this.allPageSelected && this.enabledIds.some(id => this.selected.includes(id));
        },

        togglePage(checked) {
            this.selected = checked
                ? [...new Set([...this.selected, ...this.enabledIds])]
                : this.selected.filter(id => !this.enabledIds.includes(id));
        },

        openConfirmation(scope) {
            this.scope = scope;
            this.$refs.dialog.showModal();
        },

        closeConfirmation() {
            if (!this.submitting) this.$refs.dialog.close();
        },
    };
}
