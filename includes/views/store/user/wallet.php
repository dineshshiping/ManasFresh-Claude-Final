<div class="row g-4">
  <div class="col-lg-3"><?php require __DIR__ . '/nav.php'; ?></div>
  <div class="col-lg-9">
    <h1 class="h3 mb-3">My wallet</h1>
    <div id="walletRoot" data-state="loading">
      <div class="loading-state" data-show="loading"><div class="spinner-border text-brand" role="status"><span class="visually-hidden">Loading…</span></div></div>
      <div class="alert alert-danger" data-show="error" role="alert" hidden><span data-error-text></span></div>
      <div data-show="ready" hidden>
        <div class="row g-3 mb-4">
          <div class="col-md-5"><div class="card card-body h-100 wallet-balance">
            <div class="small text-muted">Available balance</div>
            <div class="display-6 fw-semibold" id="wBalance">₹0.00</div>
          </div></div>
          <div class="col-md-7"><form class="card card-body h-100" id="rechargeForm" novalidate>
            <h2 class="h6">Add money</h2>
            <p class="small text-muted mb-2" id="wLimits"></p>
            <div class="small mb-2" id="wInstructions"></div>
            <div class="row g-2">
              <div class="col-sm-5"><label class="form-label small" for="wAmount">Amount (₹)</label><input class="form-control" id="wAmount" name="amount" inputmode="decimal" required aria-describedby="err-amount"><div class="invalid-feedback" id="err-amount"></div></div>
              <div class="col-sm-7"><label class="form-label small" for="wRef">Reference (optional)</label><input class="form-control" id="wRef" name="reference_note" maxlength="255"></div>
              <div class="col-12"><label class="form-label small" for="wFile">Payment screenshot</label><input class="form-control" id="wFile" name="file" type="file" accept="image/jpeg,image/png,image/webp" required aria-describedby="err-file"><div class="invalid-feedback" id="err-file"></div></div>
            </div>
            <button class="btn btn-brand mt-3" type="submit">Submit recharge request</button>
          </form></div>
        </div>
        <h2 class="h5">Recharge requests</h2>
        <div class="table-responsive mb-4"><table class="table table-sm"><thead><tr><th>Date</th><th class="text-end">Amount</th><th>Status</th><th>Note</th></tr></thead><tbody id="wRequests"></tbody></table></div>
        <h2 class="h5">Transactions</h2>
        <div class="table-responsive"><table class="table table-sm"><thead><tr><th>Date</th><th>Description</th><th class="text-end">Amount</th><th class="text-end">Balance</th></tr></thead><tbody id="wTx"></tbody></table></div>
        <p class="text-muted small" id="wEmpty" hidden>No wallet transactions yet.</p>
        <nav aria-label="Transaction pages"><ul class="pagination justify-content-center" id="wPager"></ul></nav>
      </div>
    </div>
  </div>
</div>
