{{-- Opens the print dialog once the slip has loaded, as the POS and clearance receipts do. --}}
<script>
    window.addEventListener('load', function () {
        setTimeout(function () { window.focus(); window.print(); }, 300);
    });
</script>
