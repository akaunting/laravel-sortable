<?php

namespace Akaunting\Sortable\Tests\Feature;

use Akaunting\Sortable\Tests\Models\Article;
use Akaunting\Sortable\Tests\Models\Book;
use Akaunting\Sortable\Tests\Models\Writer;
use Akaunting\Sortable\Tests\TestCase;
use Akaunting\Sortable\Traits\Sortable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Schema;

/**
 * End to end sorting through the request, with real rows.
 */
class RequestSortingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('writers', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('secret');
        });

        Schema::create('books', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('writer_id');
            $table->string('title');
        });

        Schema::create('articles', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('writer_id');
            $table->string('title');
        });

        DB::table('writers')->insert([
            ['id' => 1, 'name' => 'Ada', 'secret' => 'z'],
            ['id' => 2, 'name' => 'Cem', 'secret' => 'a'],
            ['id' => 3, 'name' => 'Bea', 'secret' => 'm'],
        ]);

        DB::table('books')->insert([
            ['writer_id' => 2, 'title' => 'by cem'],
            ['writer_id' => 1, 'title' => 'by ada'],
            ['writer_id' => 3, 'title' => 'by bea'],
            ['writer_id' => 2, 'title' => 'by cem again'],
        ]);

        DB::table('articles')->insert([
            ['writer_id' => 3, 'title' => 'article by bea'],
            ['writer_id' => 1, 'title' => 'article by ada'],
            ['writer_id' => 2, 'title' => 'article by cem'],
        ]);
    }

    public function testRelationAllowedAsAWholeCanBeSortedFromTheRequest(): void
    {
        Request::replace(['sort' => 'writer.name', 'direction' => 'asc']);

        $titles = Book::query()->sortable()->orderBy('books.id')->pluck('title')->all();

        $this->assertSame(['by ada', 'by bea', 'by cem', 'by cem again'], $titles);
    }

    public function testRelationColumnIsCheckedAgainstTheRelatedModel(): void
    {
        // "secret" is not in Writer's $sortable
        Request::replace(['sort' => 'writer.secret', 'direction' => 'asc']);

        $this->assertNull(Book::query()->sortable()->getQuery()->orders);
    }

    public function testTypedRelationCanBeSortedWithTheSchemaFallback(): void
    {
        Request::replace(['sort' => 'writer.name', 'direction' => 'desc']);

        $titles = Article::query()->sortable()->pluck('title')->all();

        $this->assertSame(['article by cem', 'article by bea', 'article by ada'], $titles);
    }

    public function testMethodsWithoutRelationReturnTypeAreNeverCalledFromTheRequest(): void
    {
        Article::$calls = [];

        foreach (['markRead.name', 'writerName.name', 'untypedWriter.name'] as $value) {
            Request::replace(['sort' => $value, 'direction' => 'asc']);

            $this->assertNull(Article::query()->sortable()->getQuery()->orders, $value);
            $this->assertCount(3, Article::query()->sortable()->get(), $value);
        }

        $this->assertSame([], Article::$calls);
    }

    public function testUntypedRelationCanStillBeSortedInCode(): void
    {
        $titles = Article::query()->sortable(['untypedWriter.name' => 'desc'])->pluck('title')->all();

        $this->assertSame(['article by cem', 'article by bea', 'article by ada'], $titles);
    }

    public function testRelationNameAsTheColumnOfTheRelatedModelIsIgnored(): void
    {
        // "books" is a relation of Writer (and in its $sortable), not a column
        Request::replace(['sort' => 'writer.books', 'direction' => 'asc']);
        $this->assertNull(Book::query()->sortable()->getQuery()->orders);

        // $sortableAs aliases of the related model need the explicit path too
        Request::replace(['sort' => 'writer.books_count', 'direction' => 'asc']);
        $this->assertNull(Book::query()->sortable()->getQuery()->orders);
        $this->assertCount(4, Book::query()->sortable()->get());
    }

    public function testSortableAsCanBeSortedFromTheRequest(): void
    {
        Request::replace(['sort' => 'books_count', 'direction' => 'desc']);

        $names = Writer::query()->withCount('books')->sortable()->orderBy('id')->pluck('name')->all();

        $this->assertSame(['Cem', 'Ada', 'Bea'], $names);
    }

    public function testRelationNameIsNotSortedAsAColumn(): void
    {
        // "writer" is allowed as a relation, ordering by a "books.writer" column would be an SQL error
        Request::replace(['sort' => 'writer', 'direction' => 'asc']);

        $this->assertNull(Book::query()->sortable()->getQuery()->orders);
        $this->assertCount(4, Book::query()->sortable()->get());
    }

    public function testCustomSortableMethodWinsOverARelationWithTheSameName(): void
    {
        Request::replace(['sort' => 'books', 'direction' => 'desc']);

        $names = Writer::query()->sortable()->orderBy('id')->pluck('name')->all();

        $this->assertSame(['Cem', 'Ada', 'Bea'], $names);
    }

    public function testUnusableRequestValuesAreIgnored(): void
    {
        $values = [
            'books.title',      // HasMany is not supported
            'delete.id',        // not a relation
            'missing.name',     // unknown relation
            'writer.',          // empty column
            '.name',            // empty relation
            'writer.name.more', // too many parts
        ];

        foreach ($values as $value) {
            Request::replace(['sort' => $value, 'direction' => 'asc']);

            $this->assertNull(Article::query()->sortable()->getQuery()->orders, $value);
            $this->assertCount(3, Article::query()->sortable()->get(), $value);
        }
    }

    public function testDefaultSortingIsUsedWhenTheRequestValueIsUnusable(): void
    {
        Request::replace(['sort' => 'books.title', 'direction' => 'asc']);

        $titles = Article::query()->sortable(['title' => 'desc'])->pluck('title')->all();

        $this->assertSame(['article by cem', 'article by bea', 'article by ada'], $titles);
    }

    public function testDefaultSortingOfAListDoesNotLeakIntoTheNextOne(): void
    {
        Book::query()->sortable(['title' => 'asc'])->get();

        $sql = Article::query()->sortable(['writer_id' => 'desc'])->toSql();

        $this->assertStringContainsString('order by "articles"."writer_id" desc', $sql);
    }

    public function testCallingSortableTwiceJoinsOnce(): void
    {
        $query = Book::query()->sortable(['writer.name' => 'asc'])->sortable(['writer.name' => 'asc']);

        $this->assertCount(1, $query->getQuery()->joins);
        $this->assertCount(4, $query->get());
    }

    public function testPlainSelectedColumnsAreQualifiedWhenJoining(): void
    {
        $titles = Book::query()->select('id', 'title')->sortable(['writer.name' => 'desc'])->orderBy('books.id')->pluck('title')->all();

        $this->assertSame(['by cem', 'by cem again', 'by bea', 'by ada'], $titles);
    }

    public function testSchemaColumnsAreReadOncePerRequest()
    {
        DB::enableQueryLog();

        Article::query()->sortable(['title' => 'asc'])->toSql();
        $first = count(DB::getQueryLog());

        Article::query()->sortable(['writer_id' => 'desc'])->toSql();
        Article::query()->sortable(['missing' => 'asc'])->toSql();

        $this->assertGreaterThan(0, $first);
        $this->assertCount($first, DB::getQueryLog());
    }

    public function testSchemaColumnCheckIsCaseInsensitive()
    {
        // The column is written as in the table, a quoted "TITLE" would not exist on PostgreSQL
        $this->assertStringContainsString('order by "articles"."title" asc', Article::query()->sortable(['TITLE' => 'asc'])->toSql());

        Request::replace(['sort' => 'TITLE', 'direction' => 'desc']);
        $this->assertStringContainsString('order by "articles"."title" desc', Article::query()->sortable()->toSql());
    }

    public function testModelMethodsNamedLikeThePackageHelpersDoNotChangeTheSorting(): void
    {
        $model = new class extends Model
        {
            use Sortable;

            protected $table = 'writers';

            public $sortable = ['name'];

            public function columnExists()
            {
                return 'model method';
            }

            public function parseParameters()
            {
                return 'model method';
            }
        };

        Request::replace(['sort' => 'name', 'direction' => 'desc']);

        $this->assertSame(['Cem', 'Bea', 'Ada'], $model->newQuery()->sortable()->pluck('name')->all());
    }

    public function testProtectedCustomSortMethodIsStillCalled(): void
    {
        $model = new class extends Model
        {
            use Sortable;

            protected $table = 'writers';

            public $sortable = ['name'];

            protected function nameSortable($query, $direction)
            {
                return $query->orderBy('secret', $direction);
            }
        };

        Request::replace(['sort' => 'name', 'direction' => 'asc']);

        $this->assertSame(['Cem', 'Bea', 'Ada'], $model->newQuery()->sortable()->pluck('name')->all());
    }
}
