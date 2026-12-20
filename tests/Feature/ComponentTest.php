<?php

namespace Akaunting\Sortable\Tests\Feature;

use Akaunting\Sortable\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;

class ComponentTest extends TestCase
{
    public function testComponentRendersLink(): void
    {
        $html = Blade::render('<x-sortablelink column="name" title="Name" />');

        $this->assertStringContainsString('href="http://localhost?sort=name&amp;direction=asc"', $html);
        $this->assertStringContainsString('>Name</a>', $html);
    }

    public function testComponentDoesNotCompileRequestPathAsBlade(): void
    {
        $this->app->instance('request', Request::create('/@php(print(chr(80).chr(87).chr(78)))'));

        $html = Blade::render('<x-sortablelink column="name" title="Name" />');

        $this->assertStringNotContainsString('PWN', $html);
        $this->assertStringContainsString('@php(print(chr(80).chr(87).chr(78)))', $html);
    }

    public function testComponentDoesNotCompileTitleAsBlade(): void
    {
        $html = Blade::render('<x-sortablelink column="name" :title="$title" />', [
            'title' => '{{ 7 * 191 }}',
        ]);

        $this->assertStringNotContainsString('1337', $html);
        $this->assertStringContainsString('{{ 7 * 191 }}', $html);
    }

    public function testComponentForwardsHtmlAttributes(): void
    {
        $html = Blade::render('<x-sortablelink column="name" title="Name" class="btn" rel="nofollow" :arguments="[\'class\' => \'active\']" />');

        $this->assertStringContainsString('class="btn active"', $html);
        $this->assertStringContainsString('rel="nofollow"', $html);
    }
}
