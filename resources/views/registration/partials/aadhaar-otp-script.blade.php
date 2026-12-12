<script>
    (function () {
        const csrf = @json(csrf_token());

        function initialise(widget) {
            if (widget.dataset.initialised) return;
            widget.dataset.initialised = 'true';

            const number = document.querySelector(widget.dataset.number);
            const token = document.querySelector(widget.dataset.token);
            const consent = widget.querySelector('.aadhaar-consent');
            const send = widget.querySelector('.aadhaar-send');
            const verify = widget.querySelector('.aadhaar-verify');
            const otp = widget.querySelector('.aadhaar-code');
            const row = widget.querySelector('.aadhaar-otp-row');
            const status = widget.querySelector('.aadhaar-status');
            let verifiedNumber = null;

            const officeBearerRow = widget.closest('.ob-row');
            if (officeBearerRow) {
                const aadhaarPanel = officeBearerRow.querySelector('.ob-aadhaar-panel');
                const manualPanel = officeBearerRow.querySelector('.ob-manual-panel');
                const methods = officeBearerRow.querySelectorAll('.ob-identity-method');
                const toggleOfficeBearerMethod = function () {
                    const useAadhaar = officeBearerRow.querySelector('.ob-identity-method:checked')?.value === 'aadhaar_otp';
                    aadhaarPanel.classList.toggle('hidden', !useAadhaar);
                    manualPanel.classList.toggle('hidden', useAadhaar);
                    number.required = useAadhaar;
                    manualPanel.querySelector('input[type="file"]').required = !useAadhaar;
                };
                methods.forEach(input => input.addEventListener('change', toggleOfficeBearerMethod));
                toggleOfficeBearerMethod();
            }

            number.addEventListener('input', function () {
                if (token.value && number.value !== verifiedNumber) {
                    token.value = '';
                    send.disabled = false;
                    send.textContent = 'Send UIDAI OTP';
                    status.textContent = 'Aadhaar number changed — please verify again.';
                    status.className = 'aadhaar-status mt-2 text-xs text-amber-700';
                }
            });

            send.addEventListener('click', async function () {
                if (!/^\d{12}$/.test(number.value)) {
                    status.textContent = 'Enter a valid 12-digit Aadhaar number.';
                    status.className = 'aadhaar-status mt-2 text-xs text-red-700';
                    return;
                }
                if (!consent.checked) {
                    status.textContent = 'Consent is required before requesting UIDAI authentication.';
                    status.className = 'aadhaar-status mt-2 text-xs text-red-700';
                    return;
                }

                send.disabled = true;
                send.textContent = 'Sending…';
                try {
                    const response = await fetch(@json(route('register.aadhaar.otp.send')), {
                        method: 'POST',
                        headers: {'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json'},
                        body: JSON.stringify({aadhaar_number: number.value, consent: true}),
                    });
                    const data = await response.json();
                    if (!response.ok) throw new Error(data.message || 'Could not request Aadhaar OTP.');

                    widget.dataset.challengeToken = data.token;
                    row.classList.remove('hidden');
                    row.classList.add('flex');
                    status.textContent = data.test_otp
                        ? 'Local test OTP: ' + data.test_otp
                        : data.message;
                    status.className = 'aadhaar-status mt-2 text-xs text-stone-700';
                    send.textContent = 'Resend UIDAI OTP';
                } catch (error) {
                    status.textContent = error.message || 'Aadhaar verification is temporarily unavailable.';
                    status.className = 'aadhaar-status mt-2 text-xs text-red-700';
                    send.textContent = 'Send UIDAI OTP';
                } finally {
                    send.disabled = false;
                }
            });

            verify.addEventListener('click', async function () {
                if (!widget.dataset.challengeToken || !/^\d{6}$/.test(otp.value)) {
                    status.textContent = 'Enter the 6-digit OTP.';
                    status.className = 'aadhaar-status mt-2 text-xs text-red-700';
                    return;
                }

                verify.disabled = true;
                try {
                    const response = await fetch(@json(route('register.aadhaar.otp.verify')), {
                        method: 'POST',
                        headers: {'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json'},
                        body: JSON.stringify({token: widget.dataset.challengeToken, otp: otp.value}),
                    });
                    const data = await response.json();
                    if (!response.ok || !data.verified) throw new Error(data.message || 'OTP verification failed.');

                    token.value = widget.dataset.challengeToken;
                    verifiedNumber = number.value;
                    row.classList.add('hidden');
                    row.classList.remove('flex');
                    send.disabled = true;
                    send.textContent = 'Aadhaar verified ✓';
                    status.textContent = '✓ Aadhaar identity verified.';
                    status.className = 'aadhaar-status mt-2 text-xs font-medium text-emerald-700';
                } catch (error) {
                    status.textContent = error.message || 'OTP verification failed.';
                    status.className = 'aadhaar-status mt-2 text-xs text-red-700';
                } finally {
                    verify.disabled = false;
                }
            });
        }

        document.querySelectorAll('.aadhaar-widget').forEach(initialise);
        new MutationObserver(function (mutations) {
            mutations.forEach(mutation => mutation.addedNodes.forEach(node => {
                if (!(node instanceof Element)) return;
                if (node.matches('.aadhaar-widget')) initialise(node);
                node.querySelectorAll?.('.aadhaar-widget').forEach(initialise);
            }));
        }).observe(document.body, {childList: true, subtree: true});

        const aadhaarPanel = document.getElementById('aadhaar-otp-panel');
        const manualPanel = document.getElementById('manual-id-panel');
        if (aadhaarPanel && manualPanel) {
            const toggle = function () {
                const method = document.querySelector('input[name="identity_verification_method"]:checked')?.value;
                const useAadhaar = method === 'aadhaar_otp';
                aadhaarPanel.classList.toggle('hidden', !useAadhaar);
                manualPanel.classList.toggle('hidden', useAadhaar);
                aadhaarPanel.querySelector('[name="aadhaar_number"]').required = useAadhaar;
                manualPanel.querySelector('[name="identity_document"]').required = !useAadhaar;
            };
            document.querySelectorAll('input[name="identity_verification_method"]').forEach(input => input.addEventListener('change', toggle));
            toggle();
        }
    })();
</script>
