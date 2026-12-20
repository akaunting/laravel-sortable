<?php

namespace Akaunting\Sortable\Tests\Feature;

use Akaunting\Sortable\Support\SortableLink;
use Akaunting\Sortable\Tests\Models\Account;
use Akaunting\Sortable\Tests\Models\Image;
use Akaunting\Sortable\Tests\Models\Member;
use Akaunting\Sortable\Tests\Models\Node;
use Akaunting\Sortable\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request as RequestFacade;
use Illuminate\Support\Facades\Schema;

class SecurityTest extends TestCase
{
    public function testSelfReferencingSortKeepsGlobalScopesOnTheBaseTable(): void
    {
        $this->createNodes();

        RequestFacade::replace(['sort' => 'parent.name', 'direction' => 'asc']);

        $names = Node::query()->sortable()->pluck('name')->all();

        // Only the live rows of company 1, never the other company or the soft deleted rows
        sort($names);
        $this->assertSame(['child of deleted', 'child of root', 'root'], $names);
    }

    public function testSelfReferencingSortOrdersByTheJoinedRow(): void
    {
        $this->createNodes();

        $sql = Node::query()->sortable(['parent.name' => 'desc'])->toSql();

        $this->assertStringContainsString('left join "nodes" as "sortable_nodes"', $sql);
        $this->assertStringContainsString('"sortable_nodes"."deleted_at" is null', $sql);
        $this->assertStringContainsString('order by "sortable_nodes"."name" desc', $sql);
        $this->assertStringContainsString('"nodes"."company_id" = ?', $sql);
    }

    public function testProtectedAllowlistOfRelatedModelIsRespected(): void
    {
        $this->createMembers();

        // Image declares a protected $sortable without "secret", the schema fallback must not be used instead
        $sql = Member::query()->sortable(['image.secret' => 'asc'])->toSql();

        $this->assertStringNotContainsString('order by', $sql);
        // Nor joined without an order
        $this->assertStringNotContainsString('join', $sql);
    }

    public function testMorphOneJoinOnlyMatchesTheParentMorphType(): void
    {
        $this->createMembers();

        $names = Member::query()->sortable(['image.url' => 'asc'])->pluck('name')->all();

        $this->assertSame(['b', 'a'], $names);
        $this->assertSame(2, Member::query()->sortable(['image.url' => 'asc'])->paginate()->total());
    }

    public function testHiddenColumnsCannotBeSortedWithAnotherCase(): void
    {
        $this->createAccounts();

        $account = new Account();

        foreach (['PASSWORD', 'Password', 'pAsSwOrD'] as $column) {
            RequestFacade::replace(['sort' => $column, 'direction' => 'asc']);

            $this->assertNull($account->scopeSortable($account->newQuery())->getQuery()->orders, $column);
        }
    }

    public function testColumnNamedScopeDoesNotCallTheScopeAgain(): void
    {
        $this->createAccounts();

        $account = new Account();

        RequestFacade::replace(['sort' => 'scope', 'direction' => 'desc']);

        $this->assertEquals(
            ['column' => 'accounts.scope', 'direction' => 'desc'],
            head($account->scopeSortable($account->newQuery())->getQuery()->orders)
        );
    }

    public function testRequestPathCannotBecomeAScriptUrl(): void
    {
        foreach (['/javascript://x%0aalert(document.domain);//x', '/javascript:alert(1)', '/data:text/html,x'] as $path) {
            $this->app->instance('request', Request::create($path));

            $link = SortableLink::render(['name']);

            $this->assertStringStartsWith('<a href="http://localhost/', $link, $path);
            $this->assertStringNotContainsString('href="javascript', $link, $path);
            $this->assertStringNotContainsString('href="data', $link, $path);
        }
    }

    public function testRequestBodyIsNotPersistedIntoLinks(): void
    {
        $this->app->instance('request', Request::create('/users?q=x', 'POST', [
            '_token'   => 'CSRFTOKEN',
            'password' => 'hunter2',
        ]));

        $link = SortableLink::render(['name']);

        $this->assertStringContainsString('q=x', $link);
        $this->assertStringNotContainsString('CSRFTOKEN', $link);
        $this->assertStringNotContainsString('hunter2', $link);
    }

    private function createNodes(): void
    {
        Schema::create('nodes', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('company_id');
            $table->unsignedInteger('parent_id')->nullable();
            $table->string('name');
            $table->string('secret')->nullable();
            $table->softDeletes();
        });

        DB::table('nodes')->insert([
            ['id' => 1, 'company_id' => 1, 'parent_id' => null, 'name' => 'root', 'deleted_at' => null],
            ['id' => 2, 'company_id' => 1, 'parent_id' => 1, 'name' => 'child of root', 'deleted_at' => null],
            ['id' => 3, 'company_id' => 1, 'parent_id' => null, 'name' => 'deleted parent', 'deleted_at' => '2026-01-01 00:00:00'],
            ['id' => 4, 'company_id' => 1, 'parent_id' => 3, 'name' => 'child of deleted', 'deleted_at' => null],
            ['id' => 5, 'company_id' => 1, 'parent_id' => 1, 'name' => 'deleted child', 'deleted_at' => '2026-01-01 00:00:00'],
            ['id' => 6, 'company_id' => 2, 'parent_id' => 1, 'name' => 'other company', 'deleted_at' => null],
        ]);
    }

    private function createMembers(): void
    {
        Schema::create('members', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
        });

        Schema::create('images', function (Blueprint $table) {
            $table->increments('id');
            $table->morphs('imageable');
            $table->string('url');
            $table->string('secret')->nullable();
        });

        DB::table('members')->insert([['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']]);
        DB::table('images')->insert([
            ['imageable_id' => 1, 'imageable_type' => Member::class, 'url' => 'b.png'],
            ['imageable_id' => 2, 'imageable_type' => Member::class, 'url' => 'a.png'],
            ['imageable_id' => 1, 'imageable_type' => 'Other\\Model', 'url' => '0.png'],
        ]);
    }

    private function createAccounts(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('password');
            $table->string('scope')->nullable();
        });
    }
}
