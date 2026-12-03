<div class="row g-4">
  <div class="col-lg-3"><?php require __DIR__ . '/nav.php'; ?></div>
  <div class="col-lg-9">
    <h1 class="h3 mb-3">My orders</h1>
    <div id="ordersRoot" data-state="loading">
      <div class="loading-state" data-show="loading"><div class="spinner-border text-brand" role="status"><span class="visually-hidden">Loading…</span></div></div>
      <div class="alert alert-danger" data-show="error" role="alert" hidden><span data-error-text></span></div>
      <div class="empty-state" data-show="empty" hidden>You have not placed any orders yet. <a href="<?= e(url('products.php')) ?>">Start shopping</a></div>
      <div data-show="ready" hidden>
        <div class="list-group" id="orderList"></div>
        <nav class="mt-3" aria-label="Order pages"><ul class="pagination justify-content-center" id="orderPager"></ul></nav>
      </div>
    </div>
  </div>
</div>
