{{--
    The optical suite prints on 80mm thermal paper (8 Dec 2026): dockets, bench sheets, statements, purchase orders,
    report prints and receipts. The shared receipt styles (black, bold, no logo, nothing under 11px) plus the bits the
    optical slips need. On screen the slip sits on a grey page with a Print button above it.
--}}
@include('cashier.partials.thermal-styles')
<style>
    @media screen {
        html { width: auto; background: #e5e7eb; }
        body { margin: 12px auto; background: #fff; min-height: 60mm; }
        .no-print { display: flex; gap: 6px; justify-content: space-between; align-items: center; margin-bottom: 8px; }
        .no-print a { font-size: 11px; }
        .no-print button { border: 2px solid #000; background: #fff; padding: 4px 10px; font: inherit; cursor: pointer; }
    }
    /* Several slips in one print (ticked dockets): each starts on its own length of paper. */
    .slip + .slip { break-before: page; page-break-before: always; }
    .rx-table th, .rx-table td { text-align: center; }
    .rx-table th:first-child, .rx-table td:first-child { text-align: left; }
    .rx-table td { font-size: 12px; }
    .big { font-size: 14px; font-weight: 900; }
    .wrap { overflow-wrap: anywhere; }
    .row-line > span:last-child { text-align: right; }
    .box { display: inline-block; width: 12px; height: 12px; border: 2px solid #000; vertical-align: -2px; margin-right: 4px; }
    .sign-line { border-top: 2px solid #000; margin-top: 22px; padding-top: 3px; font-size: 11px; }
    .num { text-align: right; white-space: nowrap; }
</style>
