<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DemoBudgetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HeaderLayoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_narrow_header_styles_keep_the_full_brand_name_on_a_second_row(): void
    {
        $html = $this->get('/login')
            ->assertOk()
            ->assertSee('Family Money', false)
            ->assertSee('id="fm-header-help"', false)
            ->assertSee('id="fm-header-theme"', false)
            ->getContent();

        $narrow = strstr($html, '@media (max-width: 479px)');
        $this->assertNotFalse($narrow);
        $narrow = strstr($narrow, '@media (min-width: 768px)', true);
        $this->assertNotFalse($narrow);
        $this->assertStringContainsString('flex-wrap: wrap;', $narrow);
        $this->assertStringContainsString('flex: 1 1 100%;', $narrow);
        $this->assertStringContainsString('overflow: visible;', $narrow);
        $this->assertStringContainsString('text-overflow: clip;', $narrow);
        $this->assertStringContainsString('margin-left: auto;', $narrow);
        $this->assertStringContainsString('justify-content: flex-end;', $narrow);
        $this->assertStringContainsString('gap: 0.35rem;', $narrow);
        $this->assertStringNotContainsString('.fm-theme-control { margin-left: auto; }', $narrow);
        $this->assertStringNotContainsString('width: 100%;', $narrow);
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
            ->assertSee('Русский', false)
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
    }
}
