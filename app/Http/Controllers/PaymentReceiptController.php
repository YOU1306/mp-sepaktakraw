<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\RegistrationApplication;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PaymentReceiptController extends Controller
{
    public function __invoke(Request $request, Payment $payment): View
    {
        abort_unless(config('payments.enabled'), 404);

        abort_unless($payment->status === Payment::STATUS_PAID || $payment->receipt_number, 404);

        $payable = $payment->payable;
        $ownsPayment = $request->user()
            && (
                ($payable instanceof User && $payable->is($request->user()))
                || ($payable instanceof RegistrationApplication && (int) $payable->user_id === (int) $request->user()->id)
            );

        abort_unless($request->hasValidSignature() || $ownsPayment, 403);

        $purpose = $payable instanceof RegistrationApplication
            ? ucfirst($payable->type).' registration fee'
            : 'Membership renewal';
        $reference = $payable instanceof RegistrationApplication
            ? $payable->reference_no
            : ($payable->user_id ?? null);
        $payerName = $payable instanceof RegistrationApplication
            ? $payable->applicant_name
            : ($payable->name ?? null);

        return view('payments.receipt', compact(
            'payment',
            'purpose',
            'reference',
            'payerName',
        ));
    }
}
