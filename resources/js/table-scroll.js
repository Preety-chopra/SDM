export function createTableScroll(Observer = globalThis.ResizeObserver) {
    let resizeObserver;

    return {
        overflows: false,
        init() {
            this.$nextTick(() => {
                this.refresh();
                resizeObserver = new Observer(() => this.refresh());
                resizeObserver.observe(this.$refs.viewport);
                resizeObserver.observe(this.$refs.table);
            });
        },
        refresh() {
            const { viewport, spacer, scrollbar } = this.$refs;
            this.overflows = viewport.scrollWidth > viewport.clientWidth;
            // SVG width gives the native scrollbar its range without inline CSS.
            spacer.setAttribute('width', viewport.scrollWidth);
            this.$nextTick(() => this.syncScroll(viewport, scrollbar));
        },
        syncScroll(source, target) {
            if (target.scrollLeft !== source.scrollLeft) {
                target.scrollLeft = source.scrollLeft;
            }
        },
        destroy() {
            resizeObserver?.disconnect();
        },
    };
}
