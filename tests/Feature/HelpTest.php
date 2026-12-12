<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HelpTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_manual_is_public_and_linked_from_the_menu(): void
    {
        $this->get('/help')
            ->assertOk()
            ->assertSee('Помощь')
            ->assertSee('Всего денег на счетах')
            ->assertSee('План месяца')
            ->assertSee('Останется к концу месяца')
            ->assertDontSee('Баланс отчётного периода')
            ->assertDontSee('Дебиторские долги')
            ->assertSee('Нам должны')
            ->assertSee('Мы должны')
            ->assertSee('Запас после кредитов')
            ->assertSee('Копилка')
            ->assertSee('На экран Домой')
            ->assertSee('Safari')
            ->assertSee('Добавить приход')
            ->assertSee('Пригласить')
            ->assertSee('Период уже закончился')
            ->assertSee('позиции плана')
            ->assertSee('Список операций')
            ->assertSee('Список покупок')
            ->assertSee('Это список «что купить», не расход.')
            ->assertSee('Список открывается из пункта «Список покупок» в «Ещё».')
            ->assertDontSee('На компьютере на бюджете остаётся кнопка «Список покупок».')
            ->assertSee('Операции под строкой плана.')
            ->assertSee('остаток долга уменьшается только на основную сумму')
            ->assertSee('Строки из раздела долгов копирование не переносит')
            ->assertSee('Запомнить пароль для этого раздела нельзя')
            ->assertSee('После трёх неверных попыток раздел блокируется')
            ->assertSee('«Запомнить меня» при входе в Family Money блокировку не снимает')
            ->assertSee('Удаление раздела или кода снова спрашивает пароль')
            ->assertSee('images/help/vault-gate.jpg', false)
            ->assertSee('images/help/vault-groups.jpg', false)
            ->assertSee('images/help/vault-codes.jpg', false)
            ->assertSee('images/help/vault-delete.jpg', false)
            ->assertSee('Личные')
            ->assertSee('Кредиты')
            ->assertSee('в день')
            ->assertSee('дд.мм.гггг')
            ->assertSee('Объекты')
            ->assertSee('Под категорией')
            ->assertSee('Сам родитель')
            ->assertSee('Название карточки — это название её категории')
            ->assertSee('Одно название расхода — одно место в бюджете.')
            ->assertSee('Короткая подпись категорию не переименовывает')
            ->assertSee('Новый контракт')
            ->assertSee('июньская видна в июне')
            ->assertSee('второй раз в заголовок «Кредит» не добавляется')
            ->assertSee('С чего начать?')
            ->assertSee('Создать аккаунт')
            ->assertSee('Начальные остатки')
            ->assertSee('images/help/register.jpg', false)
            ->assertSee('images/help/opening.jpg', false)
            ->assertSee('Поддержка')
            ->assertSee('у этого контрагента')
            ->assertSee('Дата окончания договора остаётся')
            ->assertSee('Новая ставка действует с ближайшего неоплаченного платежа')
            ->assertSee('сумма может стать больше или меньше')
            ->assertSee('← К бюджету')
            ->assertSee('На телефоне график карточками, на компьютере — таблица')
            ->assertSee('Внизу на любом экране, в том числе на широком, табы: План, Категории, Счета и Ещё')
            ->assertSee('знак вопроса: открывает эту страницу помощи')
            ->assertSee('В «Ещё» помощь тоже остаётся')
            ->assertSee('вкладка «Категории»')
            ->assertSee('вкладка «Счета»')
            ->assertDontSee('табы: Домой, План, Долги и Ещё')
            ->assertDontSee('табы: План и Ещё')
            ->assertSee('id="fm-header-help"', false)
            ->assertSee('Добавить запись в бюджет» (новая строка плана)')
            ->assertSee('aria-label="Наверх"', false);

        $this->get('/register')
            ->assertOk()
            ->assertSee('href="'.route('help', ['from' => 'register']).'"', false);

        $this->get('/help?from=register')
            ->assertOk()
            ->assertSee('← К регистрации')
            ->assertSee('href="'.route('register').'"', false)
            ->assertDontSee('← К бюджету');

        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/help')
            ->assertOk()
            ->assertSee('href="'.route('help').'"', false)
            ->assertSee('>Помощь<', false);
    }
}
