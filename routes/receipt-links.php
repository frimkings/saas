<?php

use App\Http\Controllers\Cashier\ReceiptWhatsAppController;
use Illuminate\Support\Facades\Route;

/*
 * Receipt links sent to patients by WhatsApp. Outside the "web" group on purpose: no session,
 * cookies, tenancy or usage metering, so opening a link never touches the database (a patient
 * opening it at night must not wake the hosted database). The link is checked by its signature.
 */
Route::get('/r/{code}', [ReceiptWhatsAppController::class, 'open'])
    ->where('code', '[A-Za-z0-9-]{20,60}')
    ->name('receipt.link');
