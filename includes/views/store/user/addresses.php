<?php /** @var array $states @var ?string $next */ ?>
<div class="row g-4">
  <div class="col-lg-3"><?php require __DIR__ . '/nav.php'; ?></div>
  <div class="col-lg-9">
    <div class="d-flex justify-content-between align-items-center mb-3">
      <h1 class="h3 mb-0">My addresses</h1>
      <button class="btn btn-brand btn-sm" type="button" id="addAddressBtn"><i class="bi bi-plus-lg" aria-hidden="true"></i> Add address</button>
    </div>
    <?php if ($next): ?><p class="small"><a href="<?= e($next) ?>" id="returnLink">← Return to checkout</a></p><?php endif; ?>
    <div id="addressRoot" data-state="loading">
      <div class="loading-state" data-show="loading"><div class="spinner-border text-brand" role="status"><span class="visually-hidden">Loading…</span></div></div>
      <div class="alert alert-danger" data-show="error" role="alert" hidden><span data-error-text></span></div>
      <div class="empty-state" data-show="empty" hidden>No saved addresses yet.</div>
      <div class="row row-cols-1 row-cols-md-2 g-3" id="addressCards" data-show="ready" hidden></div>
    </div>
    <form id="addressForm" class="card card-body mt-4" hidden novalidate aria-labelledby="addrFormTitle">
      <h2 class="h5" id="addrFormTitle">Add address</h2>
      <input type="hidden" name="id">
      <div class="row g-3">
        <div class="col-md-6"><label class="form-label" for="aName">Full name</label><input class="form-control" id="aName" name="name" maxlength="150" required autocomplete="name"><div class="invalid-feedback" data-err="name"></div></div>
        <div class="col-md-6"><label class="form-label" for="aPhone">Mobile number</label><input class="form-control" id="aPhone" name="phone" type="tel" maxlength="16" required autocomplete="tel"><div class="invalid-feedback" data-err="phone"></div></div>
        <div class="col-12"><label class="form-label" for="aL1">Address line 1</label><input class="form-control" id="aL1" name="address_line1" maxlength="255" required autocomplete="address-line1"><div class="invalid-feedback" data-err="address_line1"></div></div>
        <div class="col-12"><label class="form-label" for="aL2">Address line 2 (optional)</label><input class="form-control" id="aL2" name="address_line2" maxlength="255" autocomplete="address-line2"><div class="invalid-feedback" data-err="address_line2"></div></div>
        <div class="col-md-6"><label class="form-label" for="aLm">Landmark (optional)</label><input class="form-control" id="aLm" name="landmark" maxlength="150"><div class="invalid-feedback" data-err="landmark"></div></div>
        <div class="col-md-6"><label class="form-label" for="aCity">City</label><input class="form-control" id="aCity" name="city" maxlength="120" required autocomplete="address-level2"><div class="invalid-feedback" data-err="city"></div></div>
        <div class="col-md-6"><label class="form-label" for="aState">State</label>
          <select class="form-select" id="aState" name="state" required><option value="">Choose…</option><?php foreach ($states as $s): ?><option><?= e($s) ?></option><?php endforeach; ?></select>
          <div class="invalid-feedback" data-err="state"></div></div>
        <div class="col-md-3"><label class="form-label" for="aPin">Pincode</label><input class="form-control" id="aPin" name="pincode" inputmode="numeric" pattern="[1-9][0-9]{5}" maxlength="6" required autocomplete="postal-code"><div class="invalid-feedback" data-err="pincode"></div></div>
        <div class="col-md-3"><label class="form-label" for="aType">Type</label><select class="form-select" id="aType" name="address_type"><option value="home">Home</option><option value="office">Office</option><option value="other">Other</option></select></div>
        <div class="col-12 form-check ms-1"><input class="form-check-input" type="checkbox" id="aDefault" name="is_default" value="1"><label class="form-check-label" for="aDefault">Make this my default address</label></div>
      </div>
      <div class="d-flex gap-2 mt-3"><button class="btn btn-brand" type="submit">Save address</button><button class="btn btn-outline-secondary" type="button" id="cancelAddress">Cancel</button></div>
    </form>
  </div>
</div>
