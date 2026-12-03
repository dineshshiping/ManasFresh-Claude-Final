<?php /** @var string $otpMode @var array $firebaseConfig */ ?>
<div class="mx-auto auth-box">
  <h1 class="h3 mb-3">Change phone number</h1>
  <p class="text-muted small">We'll verify the new number with an OTP. After the change, you will be signed out of all other devices.</p>
  <div id="changePhoneRoot" data-otp-mode="<?= e($otpMode) ?>" data-firebase-config="<?= e(json_encode($firebaseConfig)) ?>">
    <div class="alert alert-danger" id="cpError" role="alert" hidden></div>
    <form id="cpPhoneForm" novalidate>
      <label class="form-label" for="cpPhone">New mobile number</label>
      <input class="form-control" id="cpPhone" type="tel" inputmode="tel" maxlength="16" required aria-describedby="cpPhoneErr">
      <div class="invalid-feedback d-block" id="cpPhoneErr"></div>
      <div id="recaptcha-container" class="my-2"></div>
      <button class="btn btn-brand w-100 mt-2" type="submit">Send OTP</button>
    </form>
    <form id="cpOtpForm" hidden novalidate>
      <label class="form-label" for="cpOtp">OTP sent to <span id="cpOtpPhone"></span></label>
      <input class="form-control text-center otp-input" id="cpOtp" inputmode="numeric" maxlength="6" pattern="\d{6}" autocomplete="one-time-code" required aria-describedby="cpOtpErr">
      <div class="invalid-feedback d-block" id="cpOtpErr"></div>
      <button class="btn btn-brand w-100 mt-2" type="submit">Verify &amp; change number</button>
    </form>
  </div>
</div>
