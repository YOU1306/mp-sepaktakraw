<script>
    document.addEventListener('DOMContentLoaded', function () {
        const csrf = @json(csrf_token());
        const endpoint = @json(route('register.aadhaar.secure-qr.verify'));

        function messageFrom(data, fallback) {
            const errors = data && data.errors ? Object.values(data.errors).flat() : [];
            return errors[0] || data?.message || fallback;
        }

        function initialise(widget) {
            if (widget.dataset.initialised) return;
            widget.dataset.initialised = 'true';

            const token = document.querySelector(widget.dataset.token);
            const name = document.querySelector(widget.dataset.name);
            const dob = document.querySelector(widget.dataset.dob);
            const mobile = document.querySelector(widget.dataset.mobile);
            const consent = widget.querySelector('.aadhaar-consent');
            const fileInput = widget.querySelector('.aadhaar-qr-file');
            const uploadLabel = widget.querySelector('.aadhaar-upload-label');
            const cameraButton = widget.querySelector('.aadhaar-camera');
            const stopButton = widget.querySelector('.aadhaar-camera-stop');
            const preview = widget.querySelector('.aadhaar-camera-preview');
            const status = widget.querySelector('.aadhaar-status');
            const reader = new window.AadhaarQrReader();
            let controls = null;
            let busy = false;
            let verifiedIdentity = null;

            function identity() {
                return [name?.value.trim(), dob?.value, mobile?.value.trim()].join('|');
            }

            function setStatus(text, style) {
                status.textContent = text;
                status.className = 'aadhaar-status mt-2 text-xs ' + style;
            }

            function stopCamera() {
                controls?.stop();
                controls = null;
                preview.srcObject = null;
                preview.classList.add('hidden');
                stopButton.classList.add('hidden');
                cameraButton.classList.remove('hidden');
            }

            function prerequisitesReady() {
                if (!name?.value.trim() || !dob?.value) {
                    setStatus('Enter the name and date of birth before scanning the Secure QR.', 'text-red-700');
                    return false;
                }
                if (mobile && !/^[6-9]\d{9}$/.test(mobile.value.trim())) {
                    setStatus('Enter a valid 10-digit contact number before scanning.', 'text-red-700');
                    return false;
                }
                if (!consent.checked) {
                    setStatus('Voluntary consent is required before offline verification.', 'text-red-700');
                    return false;
                }
                return true;
            }

            async function verifyPayload(payload) {
                if (busy || !prerequisitesReady()) return;
                busy = true;
                uploadLabel.classList.add('pointer-events-none', 'opacity-60');
                cameraButton.disabled = true;
                setStatus('Authenticating the UIDAI signature…', 'text-stone-700');

                try {
                    const response = await fetch(endpoint, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrf,
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify({
                            qr_payload: payload,
                            name: name.value,
                            dob: dob.value,
                            mobile: mobile?.value || null,
                            consent: true,
                        }),
                    });
                    const data = await response.json();
                    if (!response.ok || !data.verified) {
                        throw new Error(messageFrom(data, 'Secure QR verification failed.'));
                    }

                    token.value = data.token;
                    verifiedIdentity = identity();
                    setStatus('✓ Verified offline: ' + data.masked_aadhaar + '. UIDAI signature and application details match.', 'font-medium text-emerald-700');
                    uploadLabel.classList.add('hidden');
                    cameraButton.classList.add('hidden');
                    stopButton.classList.add('hidden');
                } catch (error) {
                    token.value = '';
                    setStatus(error.message || 'Secure QR verification failed.', 'text-red-700');
                } finally {
                    busy = false;
                    uploadLabel.classList.remove('pointer-events-none', 'opacity-60');
                    cameraButton.disabled = false;
                    stopCamera();
                }
            }

            [name, dob, mobile].filter(Boolean).forEach(function (field) {
                field.addEventListener('input', function () {
                    if (token.value && identity() !== verifiedIdentity) {
                        token.value = '';
                        uploadLabel.classList.remove('hidden');
                        cameraButton.classList.remove('hidden');
                        setStatus('Application details changed — scan the Secure QR again.', 'text-amber-700');
                    }
                });
            });

            fileInput.addEventListener('change', async function () {
                const file = fileInput.files?.[0];
                fileInput.value = '';
                if (!file || !prerequisitesReady()) return;
                if (!file.type.startsWith('image/') || file.size > 10 * 1024 * 1024) {
                    setStatus('Choose a JPG, PNG or WebP image no larger than 10 MB.', 'text-red-700');
                    return;
                }

                const url = URL.createObjectURL(file);
                try {
                    setStatus('Reading Secure QR image…', 'text-stone-700');
                    const result = await reader.decodeFromImageUrl(url);
                    await verifyPayload(result.getText());
                } catch (error) {
                    setStatus('No readable Aadhaar Secure QR was found. Use a clear, uncropped image.', 'text-red-700');
                } finally {
                    URL.revokeObjectURL(url);
                }
            });

            cameraButton.addEventListener('click', async function () {
                if (!prerequisitesReady()) return;
                cameraButton.classList.add('hidden');
                stopButton.classList.remove('hidden');
                preview.classList.remove('hidden');
                setStatus('Point the camera at the large Aadhaar Secure QR.', 'text-stone-700');

                try {
                    controls = await reader.decodeFromConstraints(
                        { video: { facingMode: { ideal: 'environment' } }, audio: false },
                        preview,
                        function (result) {
                            if (result && !busy) verifyPayload(result.getText());
                        },
                    );
                } catch (error) {
                    stopCamera();
                    setStatus('Camera access is unavailable. Upload a clear QR image instead.', 'text-red-700');
                }
            });

            stopButton.addEventListener('click', stopCamera);

            const officeBearerRow = widget.closest('.ob-row');
            if (officeBearerRow) {
                const aadhaarPanel = officeBearerRow.querySelector('.ob-aadhaar-panel');
                const manualPanel = officeBearerRow.querySelector('.ob-manual-panel');
                const methods = officeBearerRow.querySelectorAll('.ob-identity-method');
                const toggle = function () {
                    const useAadhaar = officeBearerRow.querySelector('.ob-identity-method:checked')?.value === 'aadhaar_qr';
                    aadhaarPanel.classList.toggle('hidden', !useAadhaar);
                    manualPanel.classList.toggle('hidden', useAadhaar);
                    dob.required = useAadhaar;
                    manualPanel.querySelector('input[type="file"]').required = !useAadhaar;
                    if (!useAadhaar) stopCamera();
                };
                methods.forEach(input => input.addEventListener('change', toggle));
                toggle();
            }
        }

        document.querySelectorAll('.aadhaar-qr-widget').forEach(initialise);
        new MutationObserver(function (mutations) {
            mutations.forEach(mutation => mutation.addedNodes.forEach(node => {
                if (!(node instanceof Element)) return;
                if (node.matches('.aadhaar-qr-widget')) initialise(node);
                node.querySelectorAll?.('.aadhaar-qr-widget').forEach(initialise);
            }));
        }).observe(document.body, { childList: true, subtree: true });

        const aadhaarPanel = document.getElementById('aadhaar-qr-panel');
        const manualPanel = document.getElementById('manual-id-panel');
        if (aadhaarPanel && manualPanel) {
            const toggle = function () {
                const method = document.querySelector('input[name="identity_verification_method"]:checked')?.value;
                const useAadhaar = method === 'aadhaar_qr';
                aadhaarPanel.classList.toggle('hidden', !useAadhaar);
                manualPanel.classList.toggle('hidden', useAadhaar);
                manualPanel.querySelector('[name="identity_document"]').required = !useAadhaar;
            };
            document.querySelectorAll('input[name="identity_verification_method"]').forEach(input => input.addEventListener('change', toggle));
            toggle();
        }
    });
</script>
