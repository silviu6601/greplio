<script>
    (() => {
        // Open the folded group that holds the current page; the browser remembers folded groups.
        const openActiveGroup = () => {
            const label = document.querySelector('.fi-sidebar-item.fi-active')?.closest('.fi-sidebar-group')?.dataset.groupLabel;
            const sidebar = window.Alpine?.store('sidebar');
            if (label && sidebar?.groupIsCollapsed(label)) sidebar.toggleCollapsedGroup(label);
        };
        // A table wider than the screen must be scrollable from the keyboard.
        const reachScrollingTables = () => document.querySelectorAll('.fi-ta-content-ctn').forEach((table) => {
            if (table.scrollWidth > table.clientWidth) {
                table.tabIndex = 0;
                table.setAttribute('role', 'region');
                table.setAttribute('aria-label', @js(__('Table, scrolls sideways')));
            }
        });
        document.addEventListener('alpine:initialized', () => setTimeout(() => { openActiveGroup(); reachScrollingTables(); }));
        document.addEventListener('livewire:init', () => Livewire.hook('commit', ({ succeed }) => succeed(() => setTimeout(reachScrollingTables))));
    })();
</script>
