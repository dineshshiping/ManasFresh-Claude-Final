<div class="row g-4">
  <div class="col-lg-3"><?php require __DIR__ . '/nav.php'; ?></div>
  <div class="col-lg-9">
    <h1 class="h3 mb-3">My profile</h1>
    <div id="profileRoot" data-state="loading">
      <div class="loading-state" data-show="loading"><div class="spinner-border text-brand" role="status"><span class="visually-hidden">Loading…</span></div></div>
      <div class="alert alert-danger" data-show="error" role="alert" hidden><span data-error-text></span></div>
      <div data-show="ready" hidden>
        <div class="alert alert-info" id="completeProfile" hidden>Please complete your profile.</div>
        <form id="profileForm" class="card card-body mb-4" novalidate>
          <div class="mb-3">
            <label class="form-label" for="pName">Full name</label>
            <input class="form-control" id="pName" name="name" maxlength="150" autocomplete="name" required aria-describedby="err-name">
            <div class="invalid-feedback" id="err-name"></div>
          </div>
          <div class="mb-3">
            <label class="form-label" for="pEmail">Email (optional)</label>
            <input class="form-control" id="pEmail" name="email" type="email" maxlength="190" autocomplete="email" aria-describedby="err-email">
            <div class="invalid-feedback" id="err-email"></div>
          </div>
          <div class="mb-3">
            <span class="form-label d-block">Mobile number</span>
            <span id="pPhone" class="fw-semibold"></span> <a class="small ms-2" href="<?= e(url('user/change-phone.php')) ?>">Change</a>
          </div>
          <button class="btn btn-brand" type="submit">Save changes</button>
        </form>
        <div class="card card-body">
          <h2 class="h6">Security</h2>
          <p class="small text-muted mb-2">Signed in on <span id="pDevices">0</span> app device(s). Signing out everywhere requires an OTP.</p>
          <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-outline-secondary btn-sm" data-action="logout">Sign out</button>
            <button type="button" class="btn btn-outline-danger btn-sm" id="logoutAllBtn">Sign out of all devices</button>
          </div>
          <form id="logoutAllForm" class="mt-3" hidden novalidate>
            <label class="form-label small" for="laOtp">Enter the OTP sent to your phone</label>
            <div class="input-group input-group-sm otp-inline">
              <input class="form-control" id="laOtp" inputmode="numeric" maxlength="6" pattern="\d{6}" autocomplete="one-time-code">
              <button class="btn btn-danger" type="submit">Confirm</button>
            </div>
          </form>
        </div>
      </div>
    </div>
  </div>
</div>
