<?php /** @var string $next @var string $otpMode @var array $firebaseConfig */ ?>
<div class="mx-auto auth-box">
  <h1 class="h3 mb-3">Sign in or create an account</h1>
  <p class="text-muted">We'll send a one-time password to your mobile number.</p>
  <?php if ($otpMode === 'disabled'): ?>
    <div class="alert alert-warning">Sign-in is temporarily unavailable. Please try again later.</div>
  <?php else: ?>
  <div id="loginRoot" data-next="<?= e($next) ?>" data-otp-mode="<?= e($otpMode) ?>"
       data-firebase-config="<?= e(json_encode($firebaseConfig)) ?>">
    <div class="alert alert-danger" id="loginError" role="alert" hidden></div>
    <form id="phoneForm" novalidate>
      <label class="form-label" for="phone">Mobile number</label>
      <div class="input-group mb-1">
        <span class="input-group-text">+91</span>
        <input class="form-control" id="phone" name="phone" type="tel" inputmode="tel" autocomplete="tel-national" maxlength="15" required aria-describedby="phoneHelp phoneErr">
      </div>
      <div class="form-text" id="phoneHelp">10-digit Indian mobile number, or full number with country code.</div>
      <div class="invalid-feedback d-block" id="phoneErr"></div>
      <div id="recaptcha-container" class="my-2"></div>
      <button class="btn btn-brand w-100 mt-3" type="submit" id="sendOtpBtn">Send OTP</button>
    </form>
    <form id="otpForm" hidden novalidate>
      <p class="small">Enter the 6-digit code sent to <strong id="otpPhone"></strong>. <button type="button" class="btn btn-link btn-sm p-0" id="changeNumber">Change</button></p>
      <label class="form-label" for="otp">One-time password</label>
      <input class="form-control form-control-lg text-center otp-input" id="otp" name="otp" inputmode="numeric" autocomplete="one-time-code" pattern="\d{6}" maxlength="6" required aria-describedby="otpErr">
      <div class="invalid-feedback d-block" id="otpErr"></div>
      <button class="btn btn-brand w-100 mt-3" type="submit" id="verifyOtpBtn">Verify &amp; continue</button>
      <button class="btn btn-link w-100 mt-1" type="button" id="resendBtn" disabled>Resend OTP</button>
    </form>
  </div>
  <?php endif; ?>
</div>
