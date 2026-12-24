<?php

namespace Tests\Feature;

use App\Enums\AccountRole;
use App\Enums\CashflowType;
use App\Enums\DebtDirection;
use App\Enums\DebtKind;
use App\Enums\PlanFulfillment;
use App\Models\Account;
use App\Models\Category;
use App\Models\Debt;
use App\Models\DebtInstallment;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Budget\PeriodGenerator;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpenseDraftTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_send_an_expense_draft(): void
    {
        $this->post('/budget/expense-drafts', [
            'client_key' => 'guest-draft',
            'amount' => '4,50',
            'category_id' => 1,
            'account_id' => 1,
            'occurred_on' => '18/10/2026',
        ])->assertRedirect(route('login'));
    }

    public function test_budget_page_shows_the_offline_label_and_keeps_drafts_out_of_the_catalog_balances(): void
    {
        [$user] = $this->demoFamily();

        $page = $this->actingAs($user)->get('/budget');

        $page->assertOk()
            ->assertSee('Офлайн. Остаток будет пересчитан, когда снова будет связь с сервером.')
            ->assertDontSee('данные на 18/10/2026, 12:00, без сети могут быть старше')
            ->assertSee('id="budget-income-draft-form"', false)
            ->assertSee('id="budget-transfer-draft-form"', false)
            ->assertDontSee('id="budget-draft-open"', false)
            ->assertDontSee('id="budget-draft-send"', false)
            ->assertDontSee('при подключении интернета')
            ->assertDontSee('Offline')
            ->assertDontSee('Без сети можно смотреть снимок и записать черновик обычного расхода. Остальное ждёт связи.')
            ->assertDontSee('Черновики ждут связи')
            ->assertDontSee('Расход без сети')
            ->assertDontSee('Нет связи')
            ->assertSee('id="budget-snapshot-note"', false)
            ->assertDontSee('Ещё не в книге. В остаток и в «останется» эти суммы не входят.')
            ->assertSee('Останется к')
            ->assertSee('id="budget-offline-catalog"', false)
            ->assertSee('Выбрать файл')
            ->assertSee('Файл не выбран')
            ->assertSee('id="budget-draft-receipt"', false)
            ->assertDontSee('Choose File')
            ->assertDontSee('No file chosen');

        preg_match('/id="budget-offline-catalog">(.*?)<\/script>/s', $page->getContent(), $match);
        $catalog = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('Офлайн. Остаток будет пересчитан, когда снова будет связь с сервером.', $catalog['labels']['offline']);
        $this->assertArrayNotHasKey('snapshot', $catalog['labels']);
        $this->assertSame('Нужна связь', $catalog['labels']['need_connection']);
        $this->assertSame(route('budget.income-drafts', absolute: false), parse_url($catalog['income_accept_url'], PHP_URL_PATH));
        $this->assertSame(route('budget.transfer-drafts', absolute: false), parse_url($catalog['transfer_accept_url'], PHP_URL_PATH));
        $this->assertTrue(collect($catalog['income_categories'])->contains(fn (array $category): bool => $category['name'] === 'Доход'));
        $this->assertTrue(collect($catalog['income_accounts'])->contains(fn (array $account): bool => $account['name'] === 'Наличные'));
        $this->assertTrue(collect($catalog['transfer_accounts'])->contains(fn (array $account): bool => $account['name'] === 'Luminor Debet'));
        $this->assertArrayNotHasKey('stale', $catalog['labels']);
        $this->assertArrayNotHasKey('waiting', $catalog['labels']);
        $this->assertArrayNotHasKey('read_only', $catalog['labels']);
        $this->assertArrayNotHasKey('not_in_book', $catalog['labels']);
        $this->assertArrayNotHasKey('balance_cents', $catalog);
        $this->assertArrayNotHasKey('remaining', $catalog);
        $this->assertNotEmpty($catalog['accounts']);

        foreach ($catalog['accounts'] as $account) {
            $this->assertSame(['id', 'name'], array_keys($account));
        }

        $this->assertFalse(collect($catalog['accounts'])->contains(fn (array $account): bool => $account['name'] === 'Копилка'));
        $this->assertFalse(collect($catalog['categories'])->contains(fn (array $category): bool => $category['name'] === 'Отложить'));
        $this->assertFalse(collect($catalog['categories'])->contains(fn (array $category): bool => $category['name'] === 'Ипотека'));
        $this->assertFalse(collect($catalog['categories'])->contains(fn (array $category): bool => $category['name'] === 'Кредит'));
    }

    public function test_english_budget_page_uses_english_offline_labels(): void
    {
        [$user] = $this->demoFamily();

        $this->withHeader('Accept-Language', 'en')
            ->actingAs($user)
            ->get('/budget')
            ->assertOk()
            ->assertSee('Offline. The balance will be recalculated when the server can be reached again.')
            ->assertDontSee('data as of 18/10/2026, 12:00, without a network it may be older')
            ->assertSee('Choose file')
            ->assertSee('No file chosen')
            ->assertDontSee('when the internet is connected')
            ->assertDontSee('Офлайн. Остаток будет пересчитан, когда снова будет связь с сервером.')
            ->assertDontSee('Выбрать файл')
            ->assertDontSee('Файл не выбран');
    }

    public function test_latvian_budget_page_uses_latvian_offline_labels(): void
    {
        [$user] = $this->demoFamily();

        $this->withHeader('Accept-Language', 'lv')
            ->actingAs($user)
            ->get('/budget')
            ->assertOk()
            ->assertSee('Bezsaistē. Atlikums tiks pārrēķināts, kad atkal būs savienojums ar serveri.')
            ->assertDontSee('dati uz 18/10/2026, 12:00, bez tīkla tie var būt vecāki')
            ->assertSee('Izvēlēties failu')
            ->assertSee('Fails nav izvēlēts')
            ->assertDontSee('Offline')
            ->assertDontSee('Выбрать файл')
            ->assertDontSee('Файл не выбран')
            ->assertDontSee('Офлайн. Остаток будет пересчитан, когда снова будет связь с сервером.')
            ->assertDontSee('interneta savienojums')
            ->assertDontSee('Bez tīkla var skatīt momentuzņēmumu un ierakstīt parasta izdevuma melnrakstu. Pārējais gaida savienojumu.')
            ->assertDontSee('Melnraksti gaida savienojumu')
            ->assertDontSee('Izdevums bez tīkla')
            ->assertDontSee('Nav savienojuma')
            ->assertDontSee('Черновики ждут связи')
            ->assertDontSee('Vēl nav grāmatā. Šīs summas neietilpst atlikumā un «paliks».');
    }

    public function test_service_worker_caches_the_budget_page_and_skips_the_vault(): void
    {
        $script = (string) file_get_contents(public_path('sw.js'));

        $this->assertStringContainsString("url.pathname === '/budget'", $script);
        $this->assertStringContainsString("request.mode === 'navigate'", $script);
        $this->assertStringNotContainsString("url.pathname === '/budget' || request.mode === 'navigate'", $script);
        $this->assertStringContainsString("url.pathname.startsWith('/vault')", $script);
        $this->assertStringContainsString("url.pathname.startsWith('/storage/')", $script);
        $this->assertStringContainsString("url.pathname === '/login'", $script);
        $this->assertStringContainsString("event.data.type === 'cache-budget-shell'", $script);
        $this->assertStringContainsString("url.pathname.startsWith('/livewire-')", $script);
        $this->assertStringContainsString('ignoreSearch: true', $script);
        $this->assertStringContainsString("cache.put('/budget'", $script);
        $this->assertStringContainsString("addEventListener('install'", $script);

        $pwa = (string) file_get_contents(public_path('pwa.js'));
        $this->assertStringContainsString("type: 'cache-budget-shell'", $pwa);

        $drafts = (string) file_get_contents(public_path('offline-budget.js'));
        $this->assertStringContainsString('async function readReceipt(key)', $drafts);
        $this->assertMatchesRegularExpression('/async function readReceipt\(key\) \{[\s\S]*?catch \(error\) \{\s*return null;/', $drafts);
        $this->assertStringContainsString("labels.offline || 'Офлайн. Остаток будет пересчитан, когда снова будет связь с сервером.'", $drafts);
        $this->assertStringContainsString('FamilyMoneySiteReachable', $drafts);
        $this->assertStringContainsString("text: 'Офлайн'", $script);
        $this->assertStringContainsString("text: 'Offline'", $script);
        $this->assertStringContainsString("text: 'Bezsaistē'", $script);
        $this->assertStringContainsString("lang.startsWith('en')", $script);
        $this->assertStringContainsString('toggleSnapshotCategory', $drafts);
        $this->assertStringContainsString('data-offline-draft-line', $drafts);
        $this->assertStringContainsString("openQuick('income')", $drafts);
        $this->assertStringContainsString("click === 'openTransfer'", $drafts);
        $this->assertStringContainsString('FamilyMoneyOfflineDrafts', $drafts);
        $this->assertStringContainsString('labels.need_connection', $drafts);
        $this->assertStringNotContainsString('labels.stale', $drafts);
        $this->assertStringContainsString('/site-reachable.js', $script);
    }

    public function test_accepted_draft_records_an_expense_and_the_server_moves_the_balance(): void
    {
        [$user, $household, $food, $cash] = $this->demoFamily();
        $before = (int) $cash->balance_cents;

        $this->actingAs($user)
            ->postJson('/budget/expense-drafts', $this->draft($food->id, $cash->id))
            ->assertOk()
            ->assertJsonPath('client_key', 'shop-1')
            ->assertJsonMissingPath('balance_cents');

        $cash->refresh();
        $transaction = Transaction::query()->where('note', 'хлеб')->first();

        $this->assertNotNull($transaction);
        $this->assertSame(450, (int) $transaction->amount_cents);
        $this->assertSame($user->id, (int) $transaction->created_by);
        $this->assertSame($before - 450, (int) $cash->balance_cents);
        $this->assertSame(1, Transaction::query()->where('household_id', $household->id)->where('note', 'хлеб')->count());
    }

    public function test_the_same_client_key_does_not_record_the_expense_twice(): void
    {
        [$user, $household, $food, $cash] = $this->demoFamily();
        $before = (int) $cash->balance_cents;
        $payload = $this->draft($food->id, $cash->id);

        $first = $this->actingAs($user)->postJson('/budget/expense-drafts', $payload)->assertOk();
        $second = $this->actingAs($user)->postJson('/budget/expense-drafts', $payload)->assertOk();

        $this->assertSame($first->json('transaction_id'), $second->json('transaction_id'));
        $this->assertSame(1, Transaction::query()->where('household_id', $household->id)->where('note', 'хлеб')->count());
        $this->assertSame($before - 450, (int) $cash->fresh()->balance_cents);
    }

    public function test_a_computed_balance_is_refused_and_the_account_stays_put(): void
    {
        [$user, $household, $food, $cash] = $this->demoFamily();
        $before = (int) $cash->balance_cents;

        $this->actingAs($user)
            ->postJson('/budget/expense-drafts', [
                ...$this->draft($food->id, $cash->id),
                'balance_cents' => 1,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.balance_cents.0', 'Телефон не присылает остаток. Сервер считает его сам.');

        $this->assertSame($before, (int) $cash->fresh()->balance_cents);
        $this->assertSame(0, Transaction::query()->where('household_id', $household->id)->where('note', 'хлеб')->count());
    }

    public function test_savings_account_credit_line_and_set_aside_are_refused(): void
    {
        [$user, $household, $food, $cash] = $this->demoFamily();
        $savings = $household->accounts()->create([
            'name' => 'Копилка',
            'kind' => 'bank',
            'role' => AccountRole::Savings,
            'balance_cents' => 5000,
            'sort' => 40,
        ]);
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        $credit = $household->categories()->where('name', 'Кредит')->firstOrFail();
        $creditLine = app(PeriodGenerator::class)->addPlanLine($period, $credit, 'Платеж', 3000);
        $debt = Debt::query()->create([
            'household_id' => $household->id,
            'category_id' => $credit->id,
            'direction' => DebtDirection::Borrow,
            'kind' => DebtKind::Bank,
            'counterparty' => 'Банк',
        ]);
        DebtInstallment::query()->create([
            'debt_id' => $debt->id,
            'sequence' => 1,
            'due_on' => '2026-10-18',
            'principal_before_cents' => 10000,
            'principal_cents' => 3000,
            'interest_cents' => 0,
            'other_cents' => 0,
            'fee_cents' => 0,
            'total_cents' => 3000,
            'plan_line_id' => $creditLine->id,
        ]);
        $setAside = Category::savingsPlanFor($household);
        $setAsideLine = app(PeriodGenerator::class)->addPlanLine($period, $setAside, 'Отложить', 1000, null, null, null, PlanFulfillment::SavingsTransfer);

        $this->actingAs($user)
            ->postJson('/budget/expense-drafts', $this->draft($food->id, $savings->id, 'save-1'))
            ->assertUnprocessable()
            ->assertJsonPath('errors.account_id.0', 'Выберите счёт.');

        $this->actingAs($user)
            ->postJson('/budget/expense-drafts', [
                ...$this->draft($credit->id, $cash->id, 'credit-1'),
                'plan_line_id' => $creditLine->id,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.category_id.0', 'Кредитный платёж можно записать только при связи.');

        $this->actingAs($user)
            ->postJson('/budget/expense-drafts', $this->draft($setAside->id, $cash->id, 'aside-1'))
            ->assertUnprocessable()
            ->assertJsonPath('errors.category_id.0', 'Выберите категорию.');

        $this->actingAs($user)
            ->postJson('/budget/expense-drafts', [
                ...$this->draft($food->id, $cash->id, 'aside-line'),
                'plan_line_id' => $setAsideLine->id,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.plan_line_id.0', 'Выберите пункт плана.');

        $this->assertSame(0, Transaction::query()->where('household_id', $household->id)->whereIn('note', ['хлеб'])->where('created_by', $user->id)->where('amount_cents', 450)->count());
    }

    public function test_a_date_outside_the_current_period_stays_unrecorded(): void
    {
        [$user, $household, $food, $cash] = $this->demoFamily();

        $this->actingAs($user)
            ->postJson('/budget/expense-drafts', [
                ...$this->draft($food->id, $cash->id),
                'occurred_on' => '18/09/2026',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.occurred_on.0', 'Операцию можно записать только в текущем месяце.');

        $this->assertSame(0, Transaction::query()->where('household_id', $household->id)->where('note', 'хлеб')->count());
    }

    public function test_another_households_category_is_refused(): void
    {
        [$user, , , $cash] = $this->demoFamily();
        $other = Household::query()->create([
            'name' => 'Чужая',
            'currency' => 'EUR',
            'timezone' => 'Europe/Riga',
            'anchor_day' => 1,
        ]);
        $foreign = Category::query()->create([
            'household_id' => $other->id,
            'type' => CashflowType::Expense,
            'name' => 'Чужое',
            'sort' => 10,
        ]);

        $this->actingAs($user)
            ->postJson('/budget/expense-drafts', $this->draft($foreign->id, $cash->id))
            ->assertUnprocessable()
            ->assertJsonPath('errors.category_id.0', 'Выберите категорию.');
    }

    public function test_several_plan_lines_need_an_explicit_choice(): void
    {
        [$user, $household, $food, $cash] = $this->demoFamily();
        $period = app(PeriodGenerator::class)->periodFor($household, CarbonImmutable::now($household->timezone));
        app(PeriodGenerator::class)->addPlanLine($period, $food, 'Рынок', 1000);
        app(PeriodGenerator::class)->addPlanLine($period, $food, 'Магазин', 2000);

        $this->actingAs($user)
            ->postJson('/budget/expense-drafts', $this->draft($food->id, $cash->id))
            ->assertUnprocessable()
            ->assertJsonPath('errors.plan_line_id.0', 'Выберите пункт плана.');
    }

    public function test_a_credit_plan_category_is_refused_without_a_debt_installment(): void
    {
        [$user, $household, , $cash] = $this->demoFamily();
        $mortgage = $household->categories()->where('name', 'Ипотека')->firstOrFail();

        $this->actingAs($user)
            ->postJson('/budget/expense-drafts', $this->draft($mortgage->id, $cash->id, 'mortgage-1'))
            ->assertUnprocessable()
            ->assertJsonPath('errors.category_id.0', 'Кредитный платёж можно записать только при связи.');

        $this->assertSame(0, Transaction::query()->where('household_id', $household->id)->where('category_id', $mortgage->id)->count());
    }

    public function test_income_type_is_refused(): void
    {
        [$user, , $food, $cash] = $this->demoFamily();

        $this->actingAs($user)
            ->postJson('/budget/expense-drafts', [
                ...$this->draft($food->id, $cash->id),
                'type' => 'income',
            ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.type.0', 'Можно записать только обычный расход.');
    }

    /**
     * @return array{0: User, 1: Household, 2: Category, 3: Account}
     */
    private function demoFamily(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-18 12:00:00', 'Europe/Riga'));
        $this->seed(DemoBudgetSeeder::class);

        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();
        $household = $user->currentHousehold();

        return [
            $user,
            $household,
            $household->categories()->where('name', 'Питание')->firstOrFail(),
            $household->accounts()->where('name', 'Наличные')->firstOrFail(),
        ];
    }

    /**
     * @return array<string, int|string>
     */
    private function draft(int $categoryId, int $accountId, string $key = 'shop-1'): array
    {
        return [
            'client_key' => $key,
            'amount' => '4,50',
            'category_id' => $categoryId,
            'account_id' => $accountId,
            'occurred_on' => '18/10/2026',
            'note' => 'хлеб',
        ];
    }
}
