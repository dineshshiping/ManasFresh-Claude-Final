<?php /** @var int $orderId */ ?>
<div id="orderRoot" data-order-id="<?= (int) $orderId ?>" data-state="loading">
  <div class="loading-state" data-show="loading"><div class="spinner-border text-brand" role="status"><span class="visually-hidden">Loading…</span></div></div>
  <div class="alert alert-danger" data-show="error" role="alert" hidden><span data-error-text></span> <a href="<?= e(url('user/orders.php')) ?>">Back to orders</a></div>
  <div data-show="ready" hidden>
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
      <div>
        <h1 class="h3 mb-1">Order <span id="oNumber"></span></h1>
        <div class="small text-muted">Placed <span id="oDate"></span></div>
      </div>
      <div class="d-flex gap-2 flex-wrap">
        <span class="badge fs-6" id="oStatus"></span>
        <span class="badge fs-6 text-bg-light border" id="oPayment"></span>
      </div>
    </div>
    <div class="alert alert-info" id="oPayBox" hidden>
      <h2 class="h6">Complete your payment</h2>
      <div id="oPayInstructions" class="small mb-2"></div>
      <a class="btn btn-brand btn-sm" id="oProofLink">Upload payment proof</a>
    </div>
    <div class="row g-4">
      <div class="col-lg-8">
        <div class="card mb-3"><div class="card-body">
          <h2 class="h6">Items</h2>
          <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Item</th><th class="text-end">Qty</th><th class="text-end">Price</th><th class="text-end">Total</th></tr></thead><tbody id="oItems"></tbody></table></div>
        </div></div>
        <div class="card"><div class="card-body">
          <h2 class="h6">Status history</h2>
          <ol class="list-unstyled small mb-0 timeline" id="oHistory"></ol>
        </div></div>
      </div>
      <div class="col-lg-4">
        <div class="card mb-3"><div class="card-body small">
          <h2 class="h6">Summary</h2>
          <dl class="row mb-0" id="oTotals"></dl>
        </div></div>
        <div class="card mb-3"><div class="card-body small">
          <h2 class="h6">Delivery address</h2>
          <address class="mb-0" id="oAddress"></address>
          <div class="mt-2" id="oTracking" hidden></div>
        </div></div>
        <div class="d-grid gap-2">
          <a class="btn btn-outline-secondary btn-sm" id="oInvoice" hidden target="_blank" rel="noopener">View invoice / receipt</a>
          <button class="btn btn-outline-danger btn-sm" type="button" id="oCancel" hidden>Cancel order</button>
        </div>
      </div>
    </div>
  </div>
</div>
