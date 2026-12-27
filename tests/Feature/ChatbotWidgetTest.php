<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * UI-06: kartu sumber rujukan harus terbuka di tab yang sama agar token sesi
 * di sessionStorage tidak hilang dan percakapan chatbot tidak ter-reset.
 */
class ChatbotWidgetTest extends TestCase
{
    public function test_template_sumber_rujukan_tidak_membuka_tab_baru(): void
    {
        $html = view('user.partials.chatbot-widget')->render();

        $this->assertStringContainsString('id="chatbot-tpl-source"', $html);
        $this->assertStringContainsString('data-feedback-status', $html);
        $this->assertStringNotContainsString('target="_blank"', $html);
        $this->assertStringNotContainsString('noopener noreferrer', $html);
    }
}
