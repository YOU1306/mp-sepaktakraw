#!/usr/bin/env bash

set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CERT_DIR="${APP_DIR}/resources/certificates"
CERT_FILE="${CERT_DIR}/uidai_offline_publickey_2026.cer"
CERT_URL="https://backend.uidai.gov.in/get/files/media/document/2026-07/uidai_offline_publickey_2026.cer"
EXPECTED_SHA256="E0304B9E61EE3640ECDDAE2DB4B617F2E2678F57DBC2826C2F86AC5C04F277DF"

mkdir -p "${CERT_DIR}"
TEMP_FILE="$(mktemp)"
trap 'rm -f "${TEMP_FILE}"' EXIT

echo "Downloading UIDAI Offline e-KYC certificate from the official UIDAI host..."
curl --fail --location --proto '=https' --tlsv1.2 --silent --show-error \
  "${CERT_URL}" --output "${TEMP_FILE}"

ACTUAL_SHA256="$(
  openssl x509 -inform DER -in "${TEMP_FILE}" -noout -fingerprint -sha256 \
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

openssl x509 -inform DER -in "${TEMP_FILE}" -noout -subject -issuer -dates
install -m 0644 "${TEMP_FILE}" "${CERT_FILE}"

echo "Installed verified UIDAI certificate:"
echo "  ${CERT_FILE}"
echo "Set these production environment values:"
echo "  AADHAAR_OFFLINE_CERTIFICATES=${CERT_FILE}"
echo "  AADHAAR_OFFLINE_CERTIFICATE_FINGERPRINTS=${EXPECTED_SHA256}"
