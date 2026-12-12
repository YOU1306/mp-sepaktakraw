<script>
    (function () {
        const csrf = @json(csrf_token());
        const sendUrl = @json(route('register.otp.send'));
        const verifyUrl = @json(route('register.otp.verify'));

        function initialise(row) {
            if (row.dataset.emailVerificationInitialised) return;
            row.dataset.emailVerificationInitialised = 'true';

            const designation = row.querySelector('[name$="[designation]"]');
            const email = row.querySelector('[name$="[email]"]');
            const token = row.querySelector('.ob-email-token');
            const panel = row.querySelector('.ob-secretary-email-verification');
            const send = row.querySelector('.ob-email-send');
            const codeRow = row.querySelector('.ob-email-code-row');
            const code = row.querySelector('.ob-email-code');
            const verify = row.querySelector('.ob-email-verify');
            const status = row.querySelector('.ob-email-status');
            let challengeToken = null;
            let verifiedEmail = null;

            function setStatus(message, classes) {
                status.textContent = message;
                status.className = 'ob-email-status mt-1 text-xs ' + classes;
            }

            function toggle() {
                const secretary = designation.value === 'secretary';
                panel.classList.toggle('hidden', !secretary);
                if (!secretary) {
                    token.value = '';
                    verifiedEmail = null;
                }
            }

            designation.addEventListener('change', toggle);
            email.addEventListener('input', function () {
                if (token.value && email.value !== verifiedEmail) {
                    token.value = '';
                    challengeToken = null;
                    verifiedEmail = null;
                    send.disabled = false;
                    send.textContent = 'Send email code';
                    setStatus('Email changed — please verify it again.', 'text-amber-700');
                }
            });

            send.addEventListener('click', async function () {
                if (!email.validity.valid || !email.value) {
                    setStatus('Enter a valid Secretary email address first.', 'text-red-700');
                    return;
                }

                send.disabled = true;
                send.textContent = 'Sending…';
                try {
                    const response = await fetch(sendUrl, {
                        method: 'POST',
                        headers: {'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json'},
                        body: JSON.stringify({channel: 'email', destination: email.value}),
                    });
                    const data = await response.json();
                    if (!response.ok) throw new Error(data.message || 'Could not send the email code.');

                    challengeToken = data.token;
                    codeRow.classList.remove('hidden');
                    codeRow.classList.add('flex');
                    send.textContent = 'Resend email code';
                    setStatus(data.test_code ? 'Local test code: ' + data.test_code : 'Code sent. Check the Secretary email inbox.', 'text-stone-600');
                } catch (error) {
                    send.textContent = 'Send email code';
                    setStatus(error.message || 'Could not send the email code.', 'text-red-700');
                } finally {
                    send.disabled = false;
                }
            });

            verify.addEventListener('click', async function () {
                if (!challengeToken || !/^\d{6}$/.test(code.value)) {
                    setStatus('Enter the 6-digit email code.', 'text-red-700');
                    return;
                }

                verify.disabled = true;
                try {
                    const response = await fetch(verifyUrl, {
                        method: 'POST',
                        headers: {'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json'},
                        body: JSON.stringify({token: challengeToken, code: code.value}),
                    });
                    const data = await response.json();
                    if (!response.ok || !data.verified) throw new Error(data.message || 'Email verification failed.');

                    token.value = challengeToken;
                    verifiedEmail = email.value;
                    codeRow.classList.add('hidden');
                    codeRow.classList.remove('flex');
                    send.disabled = true;
                    send.textContent = 'Email verified ✓';
                    setStatus('✓ Secretary email verified.', 'font-medium text-emerald-700');
                } catch (error) {
                    setStatus(error.message || 'Email verification failed.', 'text-red-700');
                } finally {
                    verify.disabled = false;
                }
            });

            toggle();
        }

        document.querySelectorAll('.ob-row').forEach(initialise);
        new MutationObserver(function (mutations) {
            mutations.forEach(mutation => mutation.addedNodes.forEach(node => {
                if (!(node instanceof Element)) return;
                if (node.matches('.ob-row')) initialise(node);
                node.querySelectorAll?.('.ob-row').forEach(initialise);
            }));
        }).observe(document.getElementById('ob-container'), {childList: true, subtree: true});
    })();
</script>
