<h1 class="h3 mb-4">Your cart</h1>
<div id="cartRoot" data-state="loading">
  <div class="loading-state" data-show="loading"><div class="spinner-border text-brand" role="status"><span class="visually-hidden">Loading cart…</span></div></div>
  <div class="empty-state" data-show="guest" hidden><i class="bi bi-person fs-2 d-block mb-2" aria-hidden="true"></i>Sign in to view your cart. <a href="<?= e(url('login.php', ['next' => 'cart.php'])) ?>">Sign in</a></div>
  <div class="empty-state" data-show="empty" hidden><i class="bi bi-basket fs-2 d-block mb-2" aria-hidden="true"></i>Your cart is empty. <a href="<?= e(url('products.php')) ?>">Start shopping</a></div>
  <div class="alert alert-danger" data-show="error" role="alert" hidden><span data-error-text>Could not load your cart.</span> <button class="btn btn-link p-0" type="button" data-retry>Retry</button></div>
  <div class="row g-4" data-show="ready" hidden>
    <div class="col-lg-8">
      <ul class="list-group" id="cartItems" aria-label="Cart items"></ul>
    </div>
    <div class="col-lg-4">
      <div class="card"><div class="card-body">
        <h2 class="h5">Summary</h2>
        <dl class="row mb-2"><dt class="col-6 fw-normal">Items</dt><dd class="col-6 text-end" id="cartCount">0</dd><dt class="col-6">Subtotal</dt><dd class="col-6 text-end fw-semibold" id="cartSubtotal">₹0.00</dd></dl>
        <p class="small text-muted">Prices include GST. Shipping is calculated at checkout from your pincode.</p>
        <div class="alert alert-warning small" id="cartIssues" hidden></div>
        <a class="btn btn-brand w-100" id="checkoutBtn" href="<?= e(url('checkout.php')) ?>">Proceed to checkout</a>
      </div></div>
    </div>
  </div>
</div>
<template id="cartItemTpl">
  <li class="list-group-item d-flex gap-3 align-items-center">
    <img class="cart-thumb rounded bg-light" alt="" width="64" height="64">
    <div class="flex-grow-1">
      <a class="fw-semibold text-reset" data-name></a>
      <div class="small text-muted"><span data-unit></span> each</div>
      <div class="small text-danger" data-issue hidden></div>
    </div>
    <div class="cart-qty">
      <label class="visually-hidden" data-qty-label>Quantity</label>
      <input type="number" class="form-control form-control-sm" min="1" max="100" data-qty>
    </div>
    <div class="text-end cart-line"><span class="fw-semibold" data-line></span><br>
      <button type="button" class="btn btn-link btn-sm text-danger p-0" data-remove>Remove</button>
    </div>
  </li>
</template>
