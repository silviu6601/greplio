<script>
    (() => {
        const open = () => {
            const label = document.querySelector('.fi-sidebar-item.fi-active')?.closest('.fi-sidebar-group')?.dataset.groupLabel;
            const sidebar = window.Alpine?.store('sidebar');
            if (label && sidebar?.groupIsCollapsed(label)) sidebar.toggleCollapsedGroup(label);
        };
        document.addEventListener('alpine:initialized', () => setTimeout(open));
    })();
</script>
