@php
    // $index may be an integer (server-rendered) or the literal string __INDEX__ (JS template).
    $data = $data ?? [];
    $v = fn ($key) => is_numeric($index) ? old("office_bearers.$index.$key", $data[$key] ?? '') : '';
@endphp
<div class="ob-row rounded-lg border border-stone-200 bg-stone-50/60 p-4" data-index="{{ $index }}">
    <div class="flex items-center justify-between mb-3">
        <h3 class="text-sm font-semibold text-stone-900">Office Bearer <span class="ob-num"></span></h3>
        <button type="button" class="ob-remove text-xs font-medium text-red-600 hover:text-red-700">Remove</button>
    </div>
    <div class="grid sm:grid-cols-2 gap-4">
        <div>
            <label class="block text-xs font-medium text-stone-600 mb-1">Name <span class="text-red-500">*</span></label>
            <input type="text" id="ob-name-{{ $index }}" name="office_bearers[{{ $index }}][name]" value="{{ $v('name') }}" required
                class="w-full rounded-lg border border-stone-300 px-3 py-2 text-sm focus:border-emerald-600 focus:ring-1 focus:ring-emerald-600 outline-none">
        </div>
        <div>
            <label class="block text-xs font-medium text-stone-600 mb-1">Designation <span class="text-red-500">*</span></label>
            <select name="office_bearers[{{ $index }}][designation]" required
                class="w-full rounded-lg border border-stone-300 px-3 py-2 text-sm bg-white focus:border-emerald-600 focus:ring-1 focus:ring-emerald-600 outline-none">
                <option value="">Select</option>
                @foreach (\App\Models\OfficeBearer::DESIGNATIONS as $val => $label)
                    <option value="{{ $val }}" @selected($v('designation') === $val)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="block text-xs font-medium text-stone-600 mb-1">Contact number <span class="text-red-500">*</span></label>
            <input type="tel" id="ob-contact-{{ $index }}" name="office_bearers[{{ $index }}][contact]" value="{{ $v('contact') }}" required
                inputmode="numeric" maxlength="10" pattern="[6-9][0-9]{9}" placeholder="10-digit mobile"
                oninput="this.value = this.value.replace(/\D/g, '').slice(0, 10)"
                class="w-full rounded-lg border border-stone-300 px-3 py-2 text-sm focus:border-emerald-600 focus:ring-1 focus:ring-emerald-600 outline-none">
        </div>
        <div>
            <label class="block text-xs font-medium text-stone-600 mb-1">Phone (optional)</label>
            <input type="tel" name="office_bearers[{{ $index }}][phone]" value="{{ $v('phone') }}"
                class="w-full rounded-lg border border-stone-300 px-3 py-2 text-sm focus:border-emerald-600 focus:ring-1 focus:ring-emerald-600 outline-none">
        </div>
        <div>
            <label class="block text-xs font-medium text-stone-600 mb-1">Email <span class="text-red-500">*</span></label>
            <input type="email" id="ob-email-{{ $index }}" name="office_bearers[{{ $index }}][email]" value="{{ $v('email') }}" required
                class="w-full rounded-lg border border-stone-300 px-3 py-2 text-sm focus:border-emerald-600 focus:ring-1 focus:ring-emerald-600 outline-none">
            <input type="hidden" class="ob-email-token" name="office_bearers[{{ $index }}][email_token]">
            <div class="ob-secretary-email-verification hidden mt-2">
                <p class="mb-2 text-xs text-stone-600">The Secretary's email receives the association login credentials and must be verified.</p>
                <button type="button" class="ob-email-send rounded-md border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-700">Send email code</button>
                <div class="ob-email-code-row mt-2 hidden items-center gap-2">
                    <input type="text" inputmode="numeric" maxlength="6" placeholder="6-digit code"
                        class="ob-email-code w-32 rounded-lg border border-stone-300 px-3 py-1.5 text-sm">
                    <button type="button" class="ob-email-verify rounded-md bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white">Verify</button>
                </div>
                <p class="ob-email-status mt-1 text-xs"></p>
            </div>
        </div>
        <fieldset class="sm:col-span-2 space-y-2">
            <legend class="block text-xs font-medium text-stone-600">Identity verification</legend>
            <label class="mr-4 text-xs">
                <input type="radio" class="ob-identity-method" name="office_bearers[{{ $index }}][identity_verification_method]" value="aadhaar_qr"
                    @checked($v('identity_verification_method') === 'aadhaar_qr')> Aadhaar Secure QR
            </label>
            <label class="text-xs">
                <input type="radio" class="ob-identity-method" name="office_bearers[{{ $index }}][identity_verification_method]" value="manual"
                    @checked($v('identity_verification_method') !== 'aadhaar_qr')> Alternate ID (manual review)
            </label>
        </fieldset>
        <div class="ob-aadhaar-panel hidden sm:col-span-2">
            <div class="aadhaar-qr-widget rounded-lg border border-stone-200 bg-white p-3"
                data-name="#ob-name-{{ $index }}" data-dob="#ob-aadhaar-dob-{{ $index }}"
                data-mobile="#ob-contact-{{ $index }}" data-token="#ob-aadhaar-token-{{ $index }}">
                <input type="hidden" name="office_bearers[{{ $index }}][aadhaar_token]" id="ob-aadhaar-token-{{ $index }}">
                <label class="block text-xs font-medium text-stone-600 mb-1">Date of birth on Aadhaar</label>
                <input type="date" id="ob-aadhaar-dob-{{ $index }}" name="office_bearers[{{ $index }}][aadhaar_dob]"
                    value="{{ $v('aadhaar_dob') }}" max="{{ now()->toDateString() }}"
                    class="w-full rounded-lg border border-stone-300 px-3 py-2 text-sm">
                <p class="mt-2 text-xs text-stone-600">Scan the large Secure QR from the original Aadhaar document. The raw QR, full Aadhaar number and embedded photo are not stored.</p>
                <label class="mt-2 flex items-start gap-2 text-xs text-stone-600">
                    <input type="checkbox" class="aadhaar-consent mt-0.5">
                    <span>I voluntarily consent to Aadhaar Secure QR offline verification and understand that alternate ID is available.</span>
                </label>
                <div class="mt-2 flex flex-wrap items-center gap-2">
                    <label class="aadhaar-upload-label cursor-pointer rounded-md border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-700">
                        Upload QR image
                        <input type="file" class="aadhaar-qr-file sr-only" accept="image/jpeg,image/png,image/webp" />
                    </label>
                    <button type="button" class="aadhaar-camera rounded-md bg-emerald-700 px-3 py-1.5 text-xs font-semibold text-white">Use camera</button>
                    <button type="button" class="aadhaar-camera-stop hidden rounded-md border border-stone-300 px-3 py-1.5 text-xs font-semibold text-stone-700">Stop camera</button>
                </div>
                <video class="aadhaar-camera-preview mt-2 hidden max-h-64 w-full rounded-md bg-black object-contain" muted playsinline></video>
                <p class="aadhaar-status mt-2 text-xs text-stone-600"></p>
            </div>
        </div>
        <div class="ob-manual-panel sm:col-span-2">
            <x-reg.file name="office_bearers[{{ $index }}][identity_document]" label="Government identity document"
                hint="Passport, voter ID, driving licence or another accepted government ID." />
        </div>
        <div class="sm:col-span-2">
            <label class="block text-xs font-medium text-stone-600 mb-1">Address <span class="text-red-500">*</span></label>
            <textarea name="office_bearers[{{ $index }}][address]" rows="2" required
                class="w-full rounded-lg border border-stone-300 px-3 py-2 text-sm focus:border-emerald-600 focus:ring-1 focus:ring-emerald-600 outline-none">{{ $v('address') }}</textarea>
        </div>
    </div>
</div>
