<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HeaderLayoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_header_styles_keep_the_full_brand_name_on_one_row(): void
    {
        $html = $this->get('/login')
            ->assertOk()
            ->assertSee('Family Money', false)
            ->assertSee('id="fm-header-help"', false)
            ->assertSee('id="fm-header-theme"', false)
            ->getContent();

        $this->assertStringNotContainsString('@media (max-width: 479px)', $html);
        $this->assertStringContainsString('.fm-brand-row > a:first-child span { white-space: nowrap; overflow: visible; text-overflow: clip; }', $html);
        $this->assertStringNotContainsString('.fm-brand-row > a:first-child span { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }', $html);
    }

    public function test_signed_in_header_keeps_help_language_and_theme_after_the_brand(): void
    {
        $this->seed(DemoBudgetSeeder::class);
        $user = User::query()->where('email', 'demo@budget.test')->firstOrFail();

        $html = $this->actingAs($user)
            ->get('/budget')
            ->assertOk()
            ->assertSee('Family Money', false)
            ->assertSee('id="fm-header-help"', false)
            ->assertSee('id="fm-header-language"', false)
            ->assertSee('id="fm-header-theme"', false)
            ->getContent();

        $brand = strpos($html, 'class="fm-brand-row"');
        $tools = strpos($html, 'class="fm-header-tools"');
        $help = strpos($html, 'id="fm-header-help"');
        $language = strpos($html, 'id="fm-header-language"');
        $theme = strpos($html, 'id="fm-header-theme"');

        $this->assertNotFalse($brand);
        $this->assertNotFalse($tools);
        $this->assertNotFalse($help);
        $this->assertNotFalse($language);
        $this->assertNotFalse($theme);
        $this->assertTrue($brand < $tools);
        $this->assertTrue($tools < $help);
        $this->assertTrue($help < $language);
        $this->assertTrue($language < $theme);

        $this->assertSame(1, preg_match('/class="fm-language-trigger-name">([^<]+)</', $html, $trigger));
        $this->assertSame('ru', $trigger[1]);
        $this->assertStringContainsString('Русский', $html);
        $this->assertStringContainsString('Latviešu', $html);
        $this->assertStringContainsString('English', $html);
        $this->assertStringContainsString('data-flag="en"', $html);
    }
}
