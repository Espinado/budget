<?php

namespace App\Http\Controllers;

use App\Services\Budget\TransferDraftAcceptor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TransferDraftController extends Controller
{
    public function __invoke(Request $request, TransferDraftAcceptor $acceptor): JsonResponse
    {
        foreach (['balance', 'balance_cents', 'remaining', 'leftover', 'fact', 'amount_cents', 'closing', 'wallet'] as $forbidden) {
            if ($request->exists($forbidden)) {
                throw ValidationException::withMessages([
                    $forbidden => __('Телефон не присылает остаток. Сервер считает его сам.'),
                ]);
            }
        }

        $draft = $request->validate([
            'client_key' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'amount' => ['required', 'string', 'max:20', 'regex:/^\d+([.,]\d{1,2})?$/'],
            'from_account_id' => ['required', 'integer', 'min:1'],
            'to_account_id' => ['required', 'integer', 'min:1'],
            'occurred_on' => ['required', 'string', 'max:10'],
            'note' => ['nullable', 'string', 'max:200'],
        ], [
            'client_key.required' => __('Черновик без ключа не принят.'),
            'amount.required' => __('Укажите сумму перевода.'),
            'amount.regex' => __('Сумма в евро, до двух знаков после запятой.'),
            'from_account_id.required' => __('Выберите счёт, откуда перевести.'),
            'to_account_id.required' => __('Выберите счёт, куда перевести.'),
            'occurred_on.required' => __('Укажите дату.'),
        ]);

        $transfer = $acceptor->accept(
            $request->user()->currentHousehold(),
            $request->user(),
            $draft,
        );

        return response()->json([
            'transfer_id' => $transfer->id,
            'client_key' => $draft['client_key'],
        ]);
    }
}
