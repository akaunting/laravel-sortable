<?php

namespace Akaunting\Sortable\Tests\Feature;

use Akaunting\Sortable\Exceptions\SortableException;
use Akaunting\Sortable\Tests\Models\Author;
use Akaunting\Sortable\Tests\Models\Node;
use Akaunting\Sortable\Tests\Models\Novel;
use Akaunting\Sortable\Tests\TestCase;
use Akaunting\Sortable\Traits\Sortable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Schema;

class NestedAndMultiSortingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('countries', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
        });

        Schema::create('publishers', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('country_id');
            $table->string('name');
            $table->string('secret');
        });

        Schema::create('authors', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('publisher_id');
            $table->string('name');
        });

        Schema::create('novels', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('author_id');
            $table->string('title');
            $table->unsignedInteger('price');
        });

        DB::table('countries')->insert([
            ['id' => 1, 'name' => 'Zambia'],
            ['id' => 2, 'name' => 'Austria'],
        ]);

        DB::table('publishers')->insert([
            ['id' => 1, 'country_id' => 2, 'name' => 'Beta', 'secret' => 'a'],
            ['id' => 2, 'country_id' => 1, 'name' => 'Alpha', 'secret' => 'z'],
        ]);

        DB::table('authors')->insert([
            ['id' => 1, 'publisher_id' => 1, 'name' => 'Ada'],
            ['id' => 2, 'publisher_id' => 2, 'name' => 'Cem'],
        ]);

        DB::table('novels')->insert([
            ['id' => 1, 'author_id' => 1, 'title' => 'n1', 'price' => 10],
            ['id' => 2, 'author_id' => 2, 'title' => 'n2', 'price' => 10],
            ['id' => 3, 'author_id' => 1, 'title' => 'n3', 'price' => 5],
        ]);
    }

    public function testNestedRelationCanBeSortedFromTheRequest(): void
    {
        Request::replace(['sort' => 'author.publisher.name', 'direction' => 'asc']);

        $titles = Novel::query()->sortable()->orderBy('novels.id')->pluck('title')->all();

        $this->assertSame(['n2', 'n1', 'n3'], $titles);
    }

    public function testThreeLevelsOfRelationsCanBeSortedInCode(): void
    {
        $query = Novel::query()->sortable(['author.publisher.country.name' => 'asc'])->orderBy('novels.id');

        $this->assertSame(['n1', 'n3', 'n2'], $query->pluck('title')->all());
        $this->assertCount(3, $query->getQuery()->joins);
        $this->assertStringContainsString('order by "sortable_author_publisher_country"."name" asc', $query->toSql());
    }

    public function testRelationsAfterTheFirstMustBeListedFromTheRequest(): void
    {
        // Publisher has no $sortable: its "country" relation is not allowed after the first relation,
        // otherwise every model reachable from an allowed relation could be sorted
        Request::replace(['sort' => 'author.publisher.country.name', 'direction' => 'asc']);

        $this->assertNull(Novel::query()->sortable()->getQuery()->orders);
    }

    public function testRequestPathDepthIsLimited(): void
    {
        $model = new class extends Model
        {
            use Sortable;

            protected $table = 'novels';

            public $sortable = ['author.publisher.name'];

            public function author()
            {
                return $this->belongsTo(Author::class);
            }
        };

        config()->set('sortable.max_relation_depth', 1);

        Request::replace(['sort' => 'author.publisher.name', 'direction' => 'asc']);
        $this->assertNull($model->newQuery()->sortable()->getQuery()->orders);

        config()->set('sortable.max_relation_depth', 2);
        $this->assertNotNull($model->newQuery()->sortable()->getQuery()->orders);

        // A long self referencing path is refused before anything is built
        config()->set('sortable.max_relation_depth', 3);
        Request::replace(['sort' => str_repeat('parent.', 70) . 'name', 'direction' => 'asc']);
        $this->assertNull(Node::query()->sortable()->getQuery()->orders);
    }

    public function testLongAliasesAreHashed(): void
    {
        $sql = Node::query()->sortable([str_repeat('parent.', 9) . 'name' => 'asc'])->toSql();

        preg_match_all('/as "(sortable_[^"]+)"/', $sql, $matches);

        $this->assertCount(9, array_unique($matches[1]));

        foreach ($matches[1] as $alias) {
            $this->assertLessThanOrEqual(60, strlen($alias));
        }
    }

    public function testEveryRelationOfThePathIsCheckedAgainstItsModel(): void
    {
        $values = [
            'author.novels.title',      // "novels" is not in Author's $sortable (and HasMany is not supported)
            'author.missing.name',      // unknown relation
            'author.publisher.secret',  // hidden column of Publisher
            'author.name.more',         // "name" is not a relation
            'author..name',             // empty relation
        ];

        foreach ($values as $value) {
            Request::replace(['sort' => $value, 'direction' => 'asc']);

            $this->assertNull(Novel::query()->sortable()->getQuery()->orders, $value);
            $this->assertCount(3, Novel::query()->sortable()->get(), $value);
        }
    }

    public function testNestedPathListedInSortableIsAllowed(): void
    {
        $model = new class extends Model
        {
            use Sortable;

            protected $table = 'novels';

            public $sortable = ['author.publisher.name'];

            public function author()
            {
                return $this->belongsTo(Author::class);
            }
        };

        Request::replace(['sort' => 'author.publisher.name', 'direction' => 'desc']);
        $this->assertSame(['n1', 'n3', 'n2'], $model->newQuery()->sortable()->orderBy('novels.id')->pluck('title')->all());

        // Only the listed path, not the other columns of the relations
        Request::replace(['sort' => 'author.name', 'direction' => 'desc']);
        $this->assertNull($model->newQuery()->sortable()->getQuery()->orders);
    }

    public function testNestedSelfReferencingRelationsGetTheirOwnAlias(): void
    {
        $sql = Node::query()->sortable(['parent.parent.name' => 'asc'])->toSql();

        $this->assertStringContainsString('left join "nodes" as "sortable_nodes" on "nodes"."parent_id" = "sortable_nodes"."id"', $sql);
        $this->assertStringContainsString('left join "nodes" as "sortable_parent_parent" on "sortable_nodes"."parent_id" = "sortable_parent_parent"."id"', $sql);
        $this->assertStringContainsString('"sortable_parent_parent"."deleted_at" is null', $sql);
        $this->assertStringContainsString('order by "sortable_parent_parent"."name" asc', $sql);
    }

    public function testUnsupportedRelationInTheMiddleOfThePathThrowsBeforeJoining(): void
    {
        $query = Author::query();

        try {
            $query->sortable(['novels.title' => 'asc']);
            $this->fail('The exception was not thrown');
        } catch (SortableException $e) {
            $this->assertSame(2, $e->getCode());
        }

        $this->assertNull($query->getQuery()->joins);
    }

    public function testEveryDefaultColumnIsApplied(): void
    {
        $query = Novel::query()->sortable(['price' => 'desc', 'title' => 'asc']);

        $this->assertSame([
            ['column' => 'novels.price', 'direction' => 'desc'],
            ['column' => 'novels.title', 'direction' => 'asc'],
        ], $query->getQuery()->orders);

        $this->assertSame(['n1', 'n2', 'n3'], $query->pluck('title')->all());
    }

    public function testDefaultColumnsCanMixRelationsAndColumns(): void
    {
        $titles = Novel::query()->sortable(['author.publisher.name', 'price' => 'desc'])->orderBy('novels.id')->pluck('title')->all();

        $this->assertSame(['n2', 'n1', 'n3'], $titles);
    }

    public function testOnlyTheFirstDefaultColumnIsAddedToTheRequest(): void
    {
        Novel::query()->sortable(['price' => 'desc', 'title' => 'asc']);

        $this->assertSame('price', request()->input('sort'));
        $this->assertSame('desc', request()->input('direction'));
    }

    public function testDefaultColumnsAreTieBreakersOfTheRequestSort(): void
    {
        Request::replace(['sort' => 'price', 'direction' => 'asc']);

        $query = Novel::query()->sortable(['title' => 'desc', 'price' => 'desc']);

        // The requested column is not repeated by the defaults
        $this->assertSame([
            ['column' => 'novels.price', 'direction' => 'asc'],
            ['column' => 'novels.title', 'direction' => 'desc'],
        ], $query->getQuery()->orders);

        $this->assertSame(['n3', 'n2', 'n1'], $query->pluck('title')->all());
    }

    public function testUnusableTieBreakerIsSkipped(): void
    {
        Request::replace(['sort' => 'price', 'direction' => 'asc']);

        $query = Novel::query()->sortable(['missing.name' => 'asc', 'title' => 'desc']);

        $this->assertSame([
            ['column' => 'novels.price', 'direction' => 'asc'],
            ['column' => 'novels.title', 'direction' => 'desc'],
        ], $query->getQuery()->orders);
    }
}
