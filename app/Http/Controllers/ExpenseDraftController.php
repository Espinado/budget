<?php

namespace App\Http\Controllers;

use App\Services\Budget\ExpenseDraftAcceptor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ExpenseDraftController extends Controller
{
    public function __invoke(Request $request, ExpenseDraftAcceptor $acceptor): JsonResponse
    {
        foreach (['balance', 'balance_cents', 'remaining', 'leftover', 'fact', 'amount_cents', 'closing', 'wallet'] as $forbidden) {
            if ($request->exists($forbidden)) {
                throw ValidationException::withMessages([
                    $forbidden => __('Телефон не присылает остаток. Сервер считает его сам.'),
                ]);
            }
        }

        if ($request->exists('type') && $request->input('type') !== 'expense') {
            throw ValidationException::withMessages([
                'type' => __('Без сети можно записать только обычный расход.'),
            ]);
        }

        $draft = $request->validate([
            'client_key' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'amount' => ['required', 'string', 'max:20', 'regex:/^\d+([.,]\d{1,2})?$/'],
            'category_id' => ['required', 'integer', 'min:1'],
            'account_id' => ['required', 'integer', 'min:1'],
            'occurred_on' => ['required', 'string', 'max:10'],
            'note' => ['nullable', 'string', 'max:200'],
            'plan_line_id' => ['nullable', 'integer', 'min:1'],
            'receipt' => ['nullable', 'image', 'max:8192'],
        ], [
            'client_key.required' => __('Черновик без ключа не принят.'),
            'amount.required' => __('Укажите сумму.'),
            'amount.regex' => __('Сумма в евро, до двух знаков после запятой.'),
            'category_id.required' => __('Выберите категорию.'),
            'account_id.required' => __('Выберите счёт.'),
            'occurred_on.required' => __('Укажите дату.'),
            'receipt.image' => __('Чек должен быть фотографией.'),
            'receipt.max' => __('Фото чека больше 8 МБ.'),
        ]);

        $transaction = $acceptor->accept(
            $request->user()->currentHousehold(),
            $request->user(),
            $draft,
            $request->file('receipt'),
        );

        return response()->json([
            'transaction_id' => $transaction->id,
            'client_key' => $draft['client_key'],
        ]);
    }
}
