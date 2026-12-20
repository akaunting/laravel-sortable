<?php

namespace Akaunting\Sortable\Tests\Feature;

use Akaunting\Sortable\Exceptions\SortableException;
use Akaunting\Sortable\Tests\Models\Doc;
use Akaunting\Sortable\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Schema;

class RelationJoinTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('contacts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
        });

        Schema::create('docs', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('customer_id');
            $table->unsignedInteger('vendor_id');
            $table->nullableMorphs('owner');
            $table->string('number');
        });

        Schema::create('lines', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('doc_id');
            $table->unsignedInteger('amount');
        });

        DB::table('contacts')->insert([
            ['id' => 1, 'name' => 'Ada'],
            ['id' => 2, 'name' => 'Bea'],
            ['id' => 3, 'name' => 'Cem'],
        ]);

        // d1: Ada / Cem, d2: Bea / Ada, d3: Ada / Bea
        DB::table('docs')->insert([
            ['id' => 1, 'customer_id' => 1, 'vendor_id' => 3, 'number' => 'd1'],
            ['id' => 2, 'customer_id' => 2, 'vendor_id' => 1, 'number' => 'd2'],
            ['id' => 3, 'customer_id' => 1, 'vendor_id' => 2, 'number' => 'd3'],
        ]);

        DB::table('lines')->insert([
            ['doc_id' => 1, 'amount' => 10],
            ['doc_id' => 2, 'amount' => 20],
            ['doc_id' => 3, 'amount' => 30],
        ]);
    }

    public function testTwoRelationsToTheSameTableGetTheirOwnJoin(): void
    {
        $query = Doc::query()->sortable(['customer.name' => 'asc', 'vendor.name' => 'asc']);

        $this->assertCount(2, $query->getQuery()->joins);
        $this->assertStringContainsString('order by "contacts"."name" asc, "sortable_vendor"."name" asc', $query->toSql());
        $this->assertSame(['d3', 'd1', 'd2'], $query->pluck('number')->all());
    }

    public function testRequestSortUsesItsOwnJoinWhenTheTableIsAlreadyJoined(): void
    {
        Request::replace(['sort' => 'vendor.name', 'direction' => 'asc']);

        $query = Doc::query()->join('contacts', 'docs.customer_id', '=', 'contacts.id')->sortable();

        $this->assertStringContainsString('order by "sortable_vendor"."name" asc', $query->toSql());
        $this->assertSame(['d2', 'd3', 'd1'], $query->pluck('number')->all());
    }

    public function testTheAppsOwnJoinOnTheSameKeysIsReused(): void
    {
        $query = Doc::query()->join('contacts', 'docs.customer_id', '=', 'contacts.id')->sortable(['customer.name' => 'desc']);

        $this->assertCount(1, $query->getQuery()->joins);
    }

    public function testSelectedColumnsOfJoinedTablesAreNotQualifiedWithTheParentTable(): void
    {
        Request::replace(['sort' => 'customer.name', 'direction' => 'desc']);

        $query = Doc::query()->join('lines', 'lines.doc_id', '=', 'docs.id')->select('number', 'amount')->sortable();

        $this->assertStringContainsString('select "docs"."number", "amount"', $query->toSql());
        $this->assertSame([20, 10, 30], $query->pluck('amount')->map(fn ($v) => (int) $v)->all());
    }

    public function testMorphToIsNotSupported(): void
    {
        Request::replace(['sort' => 'owner.name', 'direction' => 'asc']);
        $this->assertNull(Doc::query()->sortable()->getQuery()->orders);

        $this->expectException(SortableException::class);
        $this->expectExceptionCode(2);

        Doc::query()->sortable(['owner.name' => 'asc']);
    }

    public function testInvalidDefaultDirectionFallsBackToAsc(): void
    {
        config()->set('sortable.default_direction', 'up');

        $query = Doc::query()->sortable('number');

        $this->assertSame([['column' => 'docs.number', 'direction' => 'asc']], $query->getQuery()->orders);
    }

    public function testComponentAttributesAreNotEscapedTwice(): void
    {
        $html = Blade::render('<x-sortablelink column="number" href="{{ $href }}" data-x="{{ $x }}" />', [
            'href' => '/docs?type=sale&status=paid',
            'x'    => 'a&b"c',
        ]);

        $this->assertStringContainsString('/docs?type=sale&amp;status=paid&amp;sort=number', $html);
        $this->assertStringContainsString('data-x="a&amp;b&quot;c"', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
    }
}
