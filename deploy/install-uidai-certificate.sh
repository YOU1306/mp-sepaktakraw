#!/usr/bin/env bash

set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CERT_DIR="${APP_DIR}/resources/certificates"
CERT_FILE="${CERT_DIR}/uidai_offline_publickey_2026.cer"
CERT_URLS=(
  "https://uidai.gov.in/images/authDoc/uidai_offline_publickey_2026.cer"
  "https://backend.uidai.gov.in/get/files/media/document/2026-07/uidai_offline_publickey_2026.cer"
)
EXPECTED_SHA256="E0304B9E61EE3640ECDDAE2DB4B617F2E2678F57DBC2826C2F86AC5C04F277DF"

mkdir -p "${CERT_DIR}"
TEMP_FILE="$(mktemp)"
trap 'rm -f "${TEMP_FILE}"' EXIT

DOWNLOAD_URL=""
for CERT_URL in "${CERT_URLS[@]}"; do
  echo "Downloading UIDAI certificate from ${CERT_URL}..."
  if ! curl --fail --location --proto '=https' --tlsv1.2 --silent --show-error \
    "${CERT_URL}" --output "${TEMP_FILE}"; then
    continue
  fi

  if openssl x509 -in "${TEMP_FILE}" -noout >/dev/null 2>&1; then
    OPENSSL_FORMAT=()
    DOWNLOAD_URL="${CERT_URL}"
    break
  fi

  if openssl x509 -inform DER -in "${TEMP_FILE}" -noout >/dev/null 2>&1; then
    OPENSSL_FORMAT=(-inform DER)
    DOWNLOAD_URL="${CERT_URL}"
    break
  fi

  echo "WARNING: UIDAI endpoint did not return a readable X.509 certificate." >&2
done

if [[ -z "${DOWNLOAD_URL}" ]]; then
  echo "ERROR: No official UIDAI endpoint returned a readable certificate." >&2
  exit 1
fi

ACTUAL_SHA256="$(
  openssl x509 "${OPENSSL_FORMAT[@]}" -in "${TEMP_FILE}" -noout -fingerprint -sha256 \
    | cut -d= -f2 \
    | tr -d ':' \
    | tr '[:lower:]' '[:upper:]'
)"

if [[ "${ACTUAL_SHA256}" != "${EXPECTED_SHA256}" ]]; then
  echo "ERROR: UIDAI certificate fingerprint mismatch." >&2
  echo "Expected: ${EXPECTED_SHA256}" >&2
  echo "Received: ${ACTUAL_SHA256}" >&2
  exit 1
fi

openssl x509 "${OPENSSL_FORMAT[@]}" -in "${TEMP_FILE}" -noout -subject -issuer -dates
install -m 0644 "${TEMP_FILE}" "${CERT_FILE}"

echo "Installed verified UIDAI certificate:"
echo "  ${CERT_FILE}"
echo "Downloaded from:"
echo "  ${DOWNLOAD_URL}"
echo "Set these production environment values:"
echo "  AADHAAR_OFFLINE_CERTIFICATES=${CERT_FILE}"
echo "  AADHAAR_OFFLINE_CERTIFICATE_FINGERPRINTS=${EXPECTED_SHA256}"
