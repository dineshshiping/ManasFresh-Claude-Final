<?php /** @var int $orderId */ ?>
<div class="mx-auto auth-box">
  <h1 class="h3 mb-3">Upload payment proof</h1>
  <div id="proofRoot" data-order-id="<?= (int) $orderId ?>" data-state="loading">
    <div class="loading-state" data-show="loading"><div class="spinner-border text-brand" role="status"><span class="visually-hidden">Loading…</span></div></div>
    <div class="alert alert-danger" data-show="error" role="alert" hidden><span data-error-text></span></div>
    <div data-show="ready" hidden>
      <p class="small">Order <strong id="ppNumber"></strong> · Amount payable <strong id="ppAmount"></strong></p>
      <div class="alert alert-light border small" id="ppInstructions"></div>
      <form id="proofForm" novalidate>
        <div class="mb-3">
          <label class="form-label" for="ppFile">Screenshot or photo of the payment</label>
          <input class="form-control" id="ppFile" name="file" type="file" accept="image/jpeg,image/png,image/webp" required aria-describedby="ppFileHelp err-file">
          <div class="form-text" id="ppFileHelp">JPEG, PNG or WebP, up to 5 MB.</div>
          <div class="invalid-feedback" id="err-file"></div>
        </div>
        <div class="mb-3">
          <label class="form-label" for="ppRef">UTR / transaction reference (optional)</label>
          <input class="form-control" id="ppRef" name="bank_reference" maxlength="150" aria-describedby="err-bank_reference">
          <div class="invalid-feedback" id="err-bank_reference"></div>
        </div>
        <button class="btn btn-brand w-100" type="submit">Upload proof</button>
      </form>
    </div>
  </div>
</div>
