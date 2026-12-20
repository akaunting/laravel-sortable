<?php

namespace Akaunting\Sortable\Tests\Feature;

use Akaunting\Sortable\Support\SortableLink;
use Akaunting\Sortable\Tests\TestCase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\HtmlString;

class LinkTest extends TestCase
{
    public function testQueryStringParameterWithBooleanStaysInLink(): void
    {
        $parameters = ['key' => 0, 'another-key' => null, 'another-one' => 1];
        Request::replace($parameters);

        $link     = SortableLink::render(['column']);
        $expected = e(http_build_query($parameters));

        $this->assertStringContainsString($expected, $link);
    }

    public function testQueryStringCanHoldArray(): void
    {
        $parameters = ['key' => ['part1', 'part2'], 'another-one' => 1];
        Request::replace($parameters);

        $link     = SortableLink::render(['column']);
        $expected = e(http_build_query($parameters));

        $this->assertStringContainsString($expected, $link);
    }

    public function testInjectTitleInQueryStrings(): void
    {
        Config::set('sortable.inject_title_as', 'title');
        SortableLink::render(['column', 'ColumnTitle']);

        $expected = ['title' => 'ColumnTitle'];

        $this->assertEquals($expected, Request::all());
    }

    public function testInjectTitleInQueryStringsIsOff(): void
    {
        Config::set('sortable.inject_title_as', null);
        SortableLink::render(['column', 'ColumnTitle']);

        $this->assertEquals([], Request::all());
    }

    public function testGeneratingAnchorAttributes(): void
    {
        $link = SortableLink::render(['column', 'ColumnTitle', ['a' => 'b'], ['c' => 'd']]);

        $icon = config('sortable.icons.default');

        $expected = '<a href="http://localhost?a=b&amp;sort=column&amp;direction=asc" c="d">ColumnTitle</a>' . SortableLink::getIconHtml($icon);

        $this->assertSame($expected, $link);
    }

    public function testGeneratingTitleWithoutFormattingFunction(): void
    {
        Config::set('sortable.formatting_function', null);
        $link = SortableLink::render(['column']);

        $icon = config('sortable.icons.default');

        $expected = '<a href="http://localhost?sort=column&amp;direction=asc">column</a>' . SortableLink::getIconHtml($icon);

        $this->assertSame($expected, $link);
    }

    public function testGeneratingTitle(): void
    {
        Config::set('sortable.formatting_function', 'ucfirst');
        Config::set('sortable.format_custom_titles', true);
        $link = SortableLink::render(['column']);

        $icon = config('sortable.icons.default');

        $expected = '<a href="http://localhost?sort=column&amp;direction=asc">Column</a>' . SortableLink::getIconHtml($icon);

        $this->assertSame($expected, $link);
    }

    public function testCustomTitle(): void
    {
        Config::set('sortable.formatting_function', 'ucfirst');
        Config::set('sortable.format_custom_titles', true);
        $link = SortableLink::render(['column', 'ColumnTitle']);

        $icon = config('sortable.icons.default');

        $expected = '<a href="http://localhost?sort=column&amp;direction=asc">ColumnTitle</a>' . SortableLink::getIconHtml($icon);

        $this->assertSame($expected, $link);
    }

    public function testCustomTitleWithoutFormatting(): void
    {
        Config::set('sortable.formatting_function', 'ucfirst');
        Config::set('sortable.format_custom_titles', false);
        $link = SortableLink::render(['column', 'ColumnTitle']);

        $icon = config('sortable.icons.default');

        $expected = '<a href="http://localhost?sort=column&amp;direction=asc">ColumnTitle</a>' . SortableLink::getIconHtml($icon);

        $this->assertSame($expected, $link);
    }

    public function testCustomTitleWithHTML(): void
    {
        Config::set('sortable.formatting_function', 'ucfirst');
        Config::set('sortable.format_custom_titles', true);
        $link = SortableLink::render(['column', new HtmlString('<em>ColumnTitle</em>')]);

        $icon = config('sortable.icons.default');

        $expected = '<a href="http://localhost?sort=column&amp;direction=asc"><em>ColumnTitle</em></a>' . SortableLink::getIconHtml($icon);

        $this->assertSame($expected, $link);
    }

    public function testCustomHrefAttribute(): void
    {
        $link = SortableLink::render(['column', 'ColumnTitle', ['a' => 'b'], ['c' => 'd', 'href' => 'http://localhost/custom-path']]);

        $icon = config('sortable.icons.default');

        $expected = '<a href="http://localhost/custom-path?a=b&amp;sort=column&amp;direction=asc" c="d">ColumnTitle</a>' . SortableLink::getIconHtml($icon);

        $this->assertSame($expected, $link);
    }

    public function testAnchorAttributesAreEscaped(): void
    {
        $link = SortableLink::render(['column', 'ColumnTitle', [], [
            'title'                 => '"><script>alert(1)</script>',
            '"><img src=x onerror=' => 'x',
            'data-ok'               => 'yes',
        ]]);

        $this->assertStringNotContainsString('<script>', $link);
        $this->assertStringNotContainsString('<img', $link);
        $this->assertStringContainsString('title="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;"', $link);
        $this->assertStringContainsString('data-ok="yes"', $link);
    }

    public function testAnchorClassIsEscaped(): void
    {
        $link = SortableLink::render(['column', 'ColumnTitle', [], ['class' => 'btn" onclick="alert(1)']]);

        $this->assertStringContainsString('class="btn&quot; onclick=&quot;alert(1)"', $link);
        $this->assertStringNotContainsString('onclick="alert', $link);
    }

    public function testScriptHrefIsRejected(): void
    {
        foreach (['javascript:alert(1)', ' JaVaScRiPt:alert(1)', "java\tscript:alert(1)", 'data:text/html,x', 'vbscript:x'] as $href) {
            $link = SortableLink::render(['column', 'ColumnTitle', [], ['href' => $href]]);

            $this->assertStringStartsWith('<a href="http://localhost?sort=column', $link, $href);
        }
    }

    public function testDirectionAnchorClassPrefix(): void
    {
        Config::set('sortable.direction_anchor_class_prefix', 'sorted');
        Config::set('sortable.active_anchor_class', 'active');

        Request::replace(['sort' => 'column', 'direction' => 'asc']);
        $this->assertStringStartsWith('<a class="active sorted-asc"', SortableLink::render(['column']));

        Request::replace(['sort' => 'column', 'direction' => 'desc']);
        $this->assertStringStartsWith('<a class="active sorted-desc"', SortableLink::render(['column']));

        Request::replace(['sort' => 'other', 'direction' => 'desc']);
        $this->assertStringStartsWith('<a href=', SortableLink::render(['column']));
    }

    public function testNullSortableIconIsNotRendered(): void
    {
        Config::set('sortable.icons.sortable', null);

        $link = SortableLink::render(['column']);

        $this->assertSame('<a href="http://localhost?sort=column&amp;direction=asc">Column</a>', $link);
    }

    public function testDirectiveRendersLink(): void
    {
        $html = Blade::render("@sortablelink('column', 'ColumnTitle')");

        $this->assertStringContainsString('href="http://localhost?sort=column&amp;direction=asc"', $html);
        $this->assertStringContainsString('>ColumnTitle</a>', $html);
    }

    public function testDirectiveWithoutArgumentsThrowsException(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Blade::compileString('@sortablelink()');
    }

    public function testCustomHrefWithQueryStringAndFragment(): void
    {
        $link = SortableLink::render(['column', 'ColumnTitle', [], ['href' => '/users?tab=1#list']]);

        $this->assertStringStartsWith('<a href="http://localhost/users?tab=1&amp;sort=column&amp;direction=asc#list"', $link);
    }

    public function testUppercaseDirectionIsRecognized(): void
    {
        Config::set('sortable.active_anchor_class', 'active');
        Config::set('sortable.direction_anchor_class_prefix', 'sorted');

        Request::replace(['sort' => 'column', 'direction' => 'DESC']);

        $link = SortableLink::render(['column']);

        $this->assertStringStartsWith('<a class="active sorted-desc"', $link);
        $this->assertStringContainsString('direction=asc', $link);
        $this->assertStringContainsString('fa fa-sort-desc', $link);
    }

    public function testFormattingFunctionAcceptsCallables(): void
    {
        Config::set('sortable.formatting_function', 'Illuminate\Support\Str::headline');

        $this->assertStringContainsString('>First Name</a>', SortableLink::render(['first_name']));
    }

    public function testCustomTitleIsNotEscapedTwiceWithoutFormatting(): void
    {
        Config::set('sortable.format_custom_titles', false);

        $link = SortableLink::render(['column', 'Q&amp;A']);

        $this->assertStringContainsString('>Q&amp;A</a>', $link);
        $this->assertStringNotContainsString('&amp;amp;', $link);
    }

    public function testInvalidUnsortedDirectionFallsBackToAsc(): void
    {
        Config::set('sortable.default_direction_unsorted', null);

        $this->assertStringContainsString('direction=asc', SortableLink::render(['column']));
    }

    public function testBooleanAnchorAttributes(): void
    {
        $link = SortableLink::render(['column', 'ColumnTitle', [], ['download' => true, 'hidden' => false]]);

        $this->assertStringContainsString('" download>', $link);
        $this->assertStringNotContainsString('hidden', $link);
    }

    public function testParseParameters(): void
    {
        $parameters  = ['column'];
        $resultArray = SortableLink::parseParameters($parameters);
        $expected    = ['column', 'column', null, [], []];
        $this->assertEquals($expected, $resultArray);

        $parameters  = ['column', 'ColumnTitle'];
        $resultArray = SortableLink::parseParameters($parameters);
        $expected    = ['column', 'column', 'ColumnTitle', [], []];
        $this->assertEquals($expected, $resultArray);

        $parameters  = ['column', 'ColumnTitle', ['world' => 'matrix']];
        $resultArray = SortableLink::parseParameters($parameters);
        $expected    = ['column', 'column', 'ColumnTitle', ['world' => 'matrix'], []];
        $this->assertEquals($expected, $resultArray);

        $parameters  = ['column', 'ColumnTitle', ['world' => 'matrix'], ['white' => 'rabbit']];
        $resultArray = SortableLink::parseParameters($parameters);
        $expected    = ['column', 'column', 'ColumnTitle', ['world' => 'matrix'], ['white' => 'rabbit']];
        $this->assertEquals($expected, $resultArray);

        $parameters  = ['relation.column'];
        $resultArray = SortableLink::parseParameters($parameters);
        $expected    = ['column', 'relation.column', null, [], []];
        $this->assertEquals($expected, $resultArray);

        $parameters  = ['relation.column', 'ColumnTitle'];
        $resultArray = SortableLink::parseParameters($parameters);
        $expected    = ['column', 'relation.column', 'ColumnTitle', [], []];
        $this->assertEquals($expected, $resultArray);

        $parameters  = ['relation.column', 'ColumnTitle', ['world' => 'matrix']];
        $resultArray = SortableLink::parseParameters($parameters);
        $expected    = ['column', 'relation.column', 'ColumnTitle', ['world' => 'matrix'], []];
        $this->assertEquals($expected, $resultArray);

        $parameters  = ['relation.column', 'ColumnTitle', ['world' => 'matrix'], ['red' => 'pill']];
        $resultArray = SortableLink::parseParameters($parameters);
        $expected    = ['column', 'relation.column', 'ColumnTitle', ['world' => 'matrix'], ['red' => 'pill']];
        $this->assertEquals($expected, $resultArray);
    }

    public function testGetOneToOneSort(): void
    {
        $sortParameter = 'relation-name.column';
        $resultArray   = SortableLink::explodeSortParameter($sortParameter);
        $expected      = ['relation-name', 'column'];
        $this->assertEquals($expected, $resultArray);

        $sortParameter = 'column';
        $resultArray   = SortableLink::explodeSortParameter($sortParameter);
        $expected      = [];
        $this->assertEquals($expected, $resultArray);

        // Nested relations: the relation path and the column
        $resultArray = SortableLink::explodeSortParameter('author.publisher.name');
        $this->assertEquals(['author.publisher', 'name'], $resultArray);
    }

    public function testNestedRelationLink(): void
    {
        Request::replace(['sort' => 'author.publisher.name', 'direction' => 'asc']);

        $link = SortableLink::render(['author.publisher.name']);

        $this->assertStringContainsString('sort=author.publisher.name&amp;direction=desc', $link);
        $this->assertStringContainsString('>Name', $link);
        $this->assertStringContainsString('-asc', $link);
    }

    public function testGetOneToOneSortThrowsException(): void
    {
        $this->expectException('\Exception');
        $this->expectExceptionCode(0);
        $sortParameter = 'relation-name..column';
        SortableLink::explodeSortParameter($sortParameter);
    }

    public function testNestedSortParameterWithAnEmptyPartThrowsException(): void
    {
        $this->expectException('\Exception');
        $this->expectExceptionCode(0);
        SortableLink::explodeSortParameter('author.publisher.');
    }

    public function testInvalidDirectionGetsNoDirectionClass(): void
    {
        Config::set('sortable.direction_anchor_class_prefix', 'sorted');

        Request::replace(['sort' => 'column', 'direction' => 'foo']);

        $this->assertStringNotContainsString('sorted-', SortableLink::render(['column']));
    }

    public function testInvalidIconConfigValuesDoNotBreakTheLink(): void
    {
        Config::set('sortable.default_direction_unsorted', ['desc']);
        Config::set('sortable.icons.wrapper', null);
        Config::set('sortable.icons.prefix', ['x']);

        $link = SortableLink::render(['column']);

        $this->assertStringContainsString('direction=asc', $link);
    }

    public function testDirectiveWithAParenthesizedFirstArgument(): void
    {
        $compiled = Blade::compileString("@sortablelink(('col' . 'umn'), 'Title')");

        $this->assertStringContainsString("render(array (('col' . 'umn'), 'Title'))", $compiled);
        $this->assertStringContainsString("render(array ('column'))", Blade::compileString("@sortablelink('column')"));
    }
}
