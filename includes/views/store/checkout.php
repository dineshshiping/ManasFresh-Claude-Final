<h1 class="h3 mb-4">Checkout</h1>
<div id="checkoutRoot" data-state="loading">
  <div class="loading-state" data-show="loading"><div class="spinner-border text-brand" role="status"><span class="visually-hidden">Loading…</span></div></div>
  <div class="empty-state" data-show="empty" hidden>Your cart is empty. <a href="<?= e(url('products.php')) ?>">Continue shopping</a></div>
  <div class="alert alert-danger" data-show="error" role="alert" hidden><span data-error-text></span> <a href="<?= e(url('cart.php')) ?>">Back to cart</a></div>
  <div class="row g-4" data-show="ready" hidden>
    <div class="col-lg-7">
      <section class="card mb-3" aria-labelledby="addrHeading"><div class="card-body">
        <div class="d-flex justify-content-between align-items-center mb-2">
          <h2 id="addrHeading" class="h5 mb-0">1. Delivery address</h2>
          <a class="small" href="<?= e(url('user/addresses.php', ['next' => 'checkout.php'])) ?>">Manage addresses</a>
        </div>
        <div id="addressList" class="vstack gap-2" role="radiogroup" aria-labelledby="addrHeading"></div>
        <p class="small text-muted mb-0" id="noAddress" hidden>You have no saved address. <a href="<?= e(url('user/addresses.php', ['next' => 'checkout.php'])) ?>">Add an address</a> to continue.</p>
      </div></section>
      <section class="card mb-3" aria-labelledby="payHeading"><div class="card-body">
        <h2 id="payHeading" class="h5">2. Payment method</h2>
        <div id="paymentList" class="vstack gap-2" role="radiogroup" aria-labelledby="payHeading"></div>
      </div></section>
      <section class="card" aria-labelledby="notesHeading"><div class="card-body">
        <h2 id="notesHeading" class="h5"><label for="orderNotes">3. Notes (optional)</label></h2>
        <textarea class="form-control" id="orderNotes" maxlength="500" rows="2"></textarea>
      </div></section>
    </div>
    <div class="col-lg-5">
      <section class="card position-sticky checkout-summary" aria-labelledby="sumHeading"><div class="card-body">
        <h2 id="sumHeading" class="h5">Order summary</h2>
        <ul class="list-unstyled small mb-3" id="quoteItems"></ul>
        <dl class="row small mb-1" id="quoteTotals"></dl>
        <details class="small mb-3"><summary>Shipping details</summary><dl class="row mt-2 mb-0" id="shipDetails"></dl></details>
        <div class="alert alert-danger small" id="quoteError" role="alert" hidden></div>
        <button class="btn btn-brand w-100" id="placeOrderBtn" type="button" disabled>Place order</button>
        <p class="small text-muted mt-2 mb-0">Totals are calculated by our server. Prices include GST; shipping is a non-taxable charge.</p>
      </div></section>
    </div>
  </div>
</div>
