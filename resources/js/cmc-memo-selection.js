import { createMemoSelectionPersistence } from './memo-selection-persistence.js';

export function createCmcMemoSelection() {
    return {
        ...createMemoSelectionPersistence(),
        action: 'assign',
        selected: [],
        actions: {},

        get offPageSelected() {
            return this.offPageIds();
        },

        init() {
            this.actions = JSON.parse(this.$el.dataset.actions || '{}');
            this.action = this.$el.dataset.initialAction || 'assign';
            this.restoreSelection(this.$el.dataset.selected);
            this.$watch('action', () => {
                this.selected = this.selected.filter((id) => this.canKeepSelection(id));
            });
        },

        availableIds() {
            return Object.entries(this.actions)
                .filter(([, actions]) => actions.includes(this.action))
                .map(([id]) => id);
        },

        isAvailable(id) {
            return (this.actions[String(id)] || []).includes(this.action);
        },

        get allPageSelected() {
            const ids = this.availableIds();

            return ids.length > 0 && ids.every((id) => this.selected.includes(id));
        },

        togglePage(checked) {
            const availableIds = this.availableIds();
            this.selected = checked
                ? [...new Set([...this.selected, ...availableIds])]
                : this.selected.filter((id) => !availableIds.includes(id));
        },
    };
}
