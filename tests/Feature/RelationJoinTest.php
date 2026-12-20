<?php

namespace Akaunting\Sortable\Tests\Feature;

use Akaunting\Sortable\Exceptions\SortableException;
use Akaunting\Sortable\Tests\Models\Doc;
use Akaunting\Sortable\Support\Sorter;
use Akaunting\Sortable\Tests\Models\Contact;
use Akaunting\Sortable\Tests\TestCase;
use Akaunting\Sortable\Traits\Sortable;
use Illuminate\Database\Eloquent\Model;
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
            $table->string('email')->default('');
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
            ['id' => 1, 'name' => 'Ada', 'email' => 'z@x'],
            ['id' => 2, 'name' => 'Bea', 'email' => 'a@x'],
            ['id' => 3, 'name' => 'Cem', 'email' => 'm@x'],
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

    public function testListedColumnWithAMethodOfTheSameNameIsNotCalledAsARelation(): void
    {
        $model = new class extends Model
        {
            use Sortable;

            public static $called = false;

            protected $table = 'docs';

            public $sortable = ['number'];

            public function number()
            {
                static::$called = true;

                return $this->belongsTo(Contact::class, 'customer_id');
            }
        };

        Request::replace(['sort' => 'number.name', 'direction' => 'asc']);
        $this->assertNull($model->newQuery()->sortable()->getQuery()->orders);
        $this->assertFalse($model::$called);

        // The column itself is still sortable
        Request::replace(['sort' => 'number', 'direction' => 'desc']);
        $this->assertSame(['d3', 'd2', 'd1'], $model->newQuery()->sortable()->pluck('number')->all());
    }

    public function testRelatedColumnWithAMethodOfTheSameNameIsSortable(): void
    {
        // Person has no $sortable and an email() method, "email" is still one of its columns
        Request::replace(['sort' => 'person.email', 'direction' => 'asc']);

        $this->assertSame(['d2', 'd1', 'd3'], Doc::query()->sortable()->orderBy('docs.id')->pluck('number')->all());
    }

    public function testExplicitPathWithAColumnTheSortingCanNotUseIsIgnored(): void
    {
        $model = new class extends Model
        {
            use Sortable;

            protected $table = 'docs';

            public $sortable = ['number', 'customer.email'];

            public function customer()
            {
                return $this->belongsTo(Contact::class, 'customer_id');
            }
        };

        // Contact only allows "name": no join without an order, the default sorting applies
        Request::replace(['sort' => 'customer.email', 'direction' => 'asc']);

        $query = $model->newQuery()->sortable(['number' => 'desc']);

        $this->assertNull($query->getQuery()->joins);
        $this->assertSame([['column' => 'docs.number', 'direction' => 'desc']], $query->getQuery()->orders);
    }

    public function testCustomMethodOfARelatedModelGetsTheAliasOfItsTable(): void
    {
        // The app joined contacts for the customer, the partner (vendor) is joined as sortable_partner
        Request::replace(['sort' => 'partner.name', 'direction' => 'asc']);

        $model = new class extends Model
        {
            use Sortable;

            protected $table = 'docs';

            public $sortable = ['partner.name'];

            public function partner()
            {
                return $this->belongsTo(\Akaunting\Sortable\Tests\Models\Partner::class, 'vendor_id');
            }
        };

        $query = $model->newQuery()->join('contacts', 'docs.customer_id', '=', 'contacts.id')->select('docs.*')->sortable();

        $this->assertStringContainsString('order by "sortable_partner"."name" asc', $query->toSql());
        $this->assertSame(['d2', 'd3', 'd1'], $query->pluck('number')->all());
    }

    public function testAliasesOfOtherJoinsAreNotReused(): void
    {
        // The app uses the alias the package would pick for another table
        $sub = DB::table('lines')->select('doc_id', 'amount');

        $query = Doc::query()->leftJoinSub($sub, 'contacts', 'contacts.doc_id', '=', 'docs.id')->sortable(['customer.name' => 'asc']);

        $this->assertStringContainsString('"contacts" as "sortable_customer"', $query->toSql());
        $this->assertSame(['d1', 'd3', 'd2'], $query->pluck('number')->all());
    }

    public function testAFailingJoinDoesNotLeaveThePreviousOnes(): void
    {
        $sorter = new class(new Doc()) extends Sorter
        {
            protected function joinRelation(\Illuminate\Database\Eloquent\Builder $query, $relation, string $parentAlias, string $relatedAlias, string $fallbackAlias): string
            {
                if ($parentAlias !== 'docs') {
                    throw new SortableException($fallbackAlias, 3);
                }

                return parent::joinRelation($query, $relation, $parentAlias, $relatedAlias, $fallbackAlias);
            }
        };

        $query = Doc::query()->select('number');

        try {
            $sorter->apply($query, ['customer.country.name' => 'asc']);
        } catch (SortableException $e) {
            // Contact has no country relation, the path fails before any join
        }

        $this->assertNull($query->getQuery()->joins);
        $this->assertSame(['number'], $query->getQuery()->columns);
    }

    public function testTypedRelationThrowingIsIgnoredFromTheRequest(): void
    {
        Request::replace(['sort' => 'broken.name', 'direction' => 'asc']);

        $this->assertNull(Doc::query()->sortable()->getQuery()->orders);
    }

    public function testUnionReturnTypeOfRelationsIsAccepted(): void
    {
        Request::replace(['sort' => 'either.name', 'direction' => 'desc']);

        $this->assertSame(['d2', 'd1', 'd3'], Doc::query()->sortable()->orderBy('docs.id')->pluck('number')->all());
    }

    public function testDynamicRelationIsAcceptedFromTheRequest(): void
    {
        Doc::resolveRelationUsing('dynamicVendor', function ($doc) {
            return $doc->belongsTo(Contact::class, 'vendor_id');
        });

        Request::replace(['sort' => 'dynamicVendor.name', 'direction' => 'asc']);

        $this->assertSame(['d2', 'd3', 'd1'], Doc::query()->sortable()->pluck('number')->all());
    }

    public function testMaxRelationDepthValues(): void
    {
        Request::replace(['sort' => 'customer.name', 'direction' => 'asc']);

        foreach ([0, '0', 1, null, 'abc', -1] as $value) {
            config()->set('sortable.max_relation_depth', $value);

            $this->assertNotNull(Doc::query()->sortable()->getQuery()->orders, var_export($value, true));
        }
    }

    public function testListedComputedColumnWithAMethodOfTheSameNameIsNotCalledAsARelation(): void
    {
        $model = new class extends Model
        {
            use Sortable;

            public static $called = false;

            protected $table = 'docs';

            public $sortable = ['score'];

            public function scoreSortable($query, $direction)
            {
                return $query->orderBy('docs.number', $direction);
            }

            public function score()
            {
                static::$called = true;

                return $this->belongsTo(Contact::class, 'customer_id');
            }
        };

        Request::replace(['sort' => 'score.name', 'direction' => 'asc']);

        $this->assertNull($model->newQuery()->sortable()->getQuery()->orders);
        $this->assertFalse($model::$called);
    }

    public function testHiddenRelationsAreNotSortableWithoutSortable(): void
    {
        $hidden = new class extends Doc
        {
            protected $table = 'docs';

            protected $hidden = ['Customer'];
        };

        $visible = new class extends Doc
        {
            protected $table = 'docs';

            protected $visible = ['number', 'vendor'];
        };

        Request::replace(['sort' => 'customer.name', 'direction' => 'asc']);

        $this->assertNull($hidden->newQuery()->sortable()->getQuery()->orders);
        $this->assertNull($visible->newQuery()->sortable()->getQuery()->orders);

        Request::replace(['sort' => 'vendor.name', 'direction' => 'asc']);

        $this->assertSame(['d2', 'd3', 'd1'], $visible->newQuery()->sortable()->pluck('number')->all());
    }

    public function testRelationsToAnotherConnectionAreIgnoredFromTheRequest(): void
    {
        Doc::resolveRelationUsing('remoteCustomer', function ($doc) {
            return $doc->belongsTo(\Akaunting\Sortable\Tests\Models\RemoteContact::class, 'customer_id');
        });

        Request::replace(['sort' => 'remoteCustomer.name', 'direction' => 'asc']);

        $query = Doc::query()->sortable();

        $this->assertNull($query->getQuery()->joins);
        $this->assertNull($query->getQuery()->orders);
    }

    public function testJoinSubAliasIsFoundWithATablePrefix(): void
    {
        config()->set('database.connections.prefixed', [
            'driver'   => 'sqlite',
            'database' => ':memory:',
            'prefix'   => 'ak_',
        ]);

        $schema = Schema::connection('prefixed');
        $schema->create('contacts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
        });
        $schema->create('docs', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('customer_id');
            $table->unsignedInteger('vendor_id');
            $table->string('number');
        });

        $db = DB::connection('prefixed');
        $db->table('contacts')->insert([['id' => 1, 'name' => 'Ada'], ['id' => 2, 'name' => 'Bea'], ['id' => 3, 'name' => 'Cem']]);
        $db->table('docs')->insert([
            ['id' => 1, 'customer_id' => 1, 'vendor_id' => 3, 'number' => 'd1'],
            ['id' => 2, 'customer_id' => 2, 'vendor_id' => 1, 'number' => 'd2'],
            ['id' => 3, 'customer_id' => 1, 'vendor_id' => 2, 'number' => 'd3'],
        ]);

        $model = new class extends Doc
        {
            protected $connection = 'prefixed';

            protected $table = 'docs';
        };

        // The app uses the alias of the contacts table for a sub query
        $sub = $db->table('contacts')->select('id', 'name');

        Request::replace(['sort' => 'vendor.name', 'direction' => 'asc']);

        $query = $model->newQuery()->joinSub($sub, 'contacts', 'contacts.id', '=', 'docs.customer_id')
            ->select('docs.*')
            ->sortable();

        $this->assertSame(['d2', 'd3', 'd1'], $query->pluck('number')->all());
    }

    public function testCustomMethodsOfTheDefaultSortingAreNotTieBreakers(): void
    {
        $model = new class extends Model
        {
            use Sortable;

            public static $calls = 0;

            protected $table = 'docs';

            public $sortable = ['number', 'customer_id'];

            public function numberSortable($query, $direction)
            {
                static::$calls++;

                return $query->orderBy('docs.number', $direction);
            }
        };

        Request::replace(['sort' => 'customer_id', 'direction' => 'asc']);

        $query = $model->newQuery()->sortable(['number' => 'desc']);

        $this->assertSame(0, $model::$calls);
        $this->assertSame([['column' => 'docs.customer_id', 'direction' => 'asc']], $query->getQuery()->orders);
    }

    public function testRelationNameInTheDefaultSortingIsSkipped(): void
    {
        // A relation listed in $sortable (for its links) is not a column of the table
        $model = new class extends Model
        {
            use Sortable;

            protected $table = 'docs';

            public $sortable = ['customer', 'number'];

            public function customer()
            {
                return $this->belongsTo(Contact::class, 'customer_id');
            }
        };

        $query = $model->newQuery()->sortable(['customer', 'number' => 'desc']);

        $this->assertSame([['column' => 'docs.number', 'direction' => 'desc']], $query->getQuery()->orders);
        $this->assertSame(['d3', 'd2', 'd1'], $query->pluck('number')->all());
    }

    public function testRequestSortOfAnotherListIsKept(): void
    {
        // The request sorts the second list (lines), the first list (docs) can not use it
        Request::replace(['sort' => 'amount', 'direction' => 'desc']);

        $line = new class extends Model
        {
            use Sortable;

            protected $table = 'lines';

            public $sortable = ['amount'];
        };

        Doc::query()->sortable(['number' => 'asc'])->get();

        $this->assertSame('amount', request()->input('sort'));
        $this->assertSame('desc', request()->input('direction'));
        $this->assertSame([30, 20, 10], $line->newQuery()->sortable(['amount' => 'asc'])->pluck('amount')->map('intval')->all());
    }

    public function testCustomMethodWithoutReturnKeepsTheQuery(): void
    {
        $model = new class extends Model
        {
            use Sortable;

            protected $table = 'docs';

            public $sortable = ['number'];

            public function numberSortable($query, $direction)
            {
                $query->orderBy('docs.number', $direction);
            }
        };

        Request::replace(['sort' => 'number', 'direction' => 'desc']);

        $this->assertSame(['d3', 'd2', 'd1'], $model->newQuery()->sortable()->pluck('number')->all());
    }

    public function testLongSelfRelationAliasesAreHashed(): void
    {
        $table = str_repeat('a', 60);

        Schema::create($table, function (Blueprint $blueprint) {
            $blueprint->increments('id');
            $blueprint->unsignedInteger('parent_id')->nullable();
            $blueprint->string('name');
        });

        $model = new class extends Model
        {
            use Sortable;

            protected $guarded = [];

            public $timestamps = false;

            public function getTable()
            {
                return str_repeat('a', 60);
            }

            public function parent()
            {
                return $this->belongsTo(static::class, 'parent_id');
            }
        };

        $sql = $model->newQuery()->sortable(['parent.name' => 'asc'])->toSql();

        $this->assertMatchesRegularExpression('/as "sortable_[0-9a-f]{16}"/', $sql);
        $this->assertStringNotContainsString('sortable_' . $table, $sql);
    }
}
