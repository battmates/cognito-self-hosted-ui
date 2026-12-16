<label class="flex gap-2"><input type="checkbox" name="verified_identity" required value="1">I have verified the customer’s identity.</label>
<label class="block">Your own RSL password
    <input class="portal-input w-full mt-2 rounded-xl border px-4 py-3" type="password" name="current_password" autocomplete="current-password" required>
</label>
@if(\App\Http\Controllers\AdminAuthenticatorController::enabled($operator))
    <label class="block">Your own authenticator code
        <input class="portal-input w-full mt-2 rounded-xl border px-4 py-3" name="operator_code" inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code" required>
    </label>
@endif
