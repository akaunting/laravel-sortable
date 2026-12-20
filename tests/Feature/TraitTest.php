<?php

namespace Akaunting\Sortable\Tests\Feature;

use Akaunting\Sortable\Exceptions\SortableException;
use Akaunting\Sortable\Support\Sorter;
use Illuminate\Database\Eloquent\Model;
use Akaunting\Sortable\Tests\Models\Account;
use Akaunting\Sortable\Tests\TestCase;
use Illuminate\Support\Arr;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Schema;

class TraitTest extends TestCase
{
    public function testSortableWithoutDefaultAndRequestParameters(): void
    {
        config()->set('sortable.default_first_column', false);
        $query = $this->user->scopeSortable($this->user->newQuery());
        $this->assertEmpty($query->getQuery()->orders);

        config()->set('sortable.default_first_column', true);
        $this->user->sortable = ['name', 'id'];

        $query = $this->user->scopeSortable($this->user->newQuery());
        $this->assertEquals([
            [
                'column'    => 'users.' . Arr::first($this->user->sortable),
                'direction' => $this->direction,
            ],
        ], $query->getQuery()->orders);

        $query = $this->post->scopeSortable($this->post->newQuery());
        $this->assertEmpty($query->getQuery()->orders);
    }

    public function testSortableWithRequestParameters(): void
    {
        config()->set('sortable.default_first_column', false);

        $usersTable = $this->user->getTable();
        Request::replace(['sort' => 'name', 'direction' => 'asc']);
        $resultArray = $this->user->scopeSortable($this->user->newQuery())->getQuery()->orders;
        $expected    = ['column' => $usersTable . '.name', 'direction' => 'asc'];
        $this->assertEquals($expected, head($resultArray));

        Request::replace(['sort' => 'name', 'direction' => 'desc']);
        $resultArray = $this->user->scopeSortable($this->user->newQuery())->getQuery()->orders;
        $expected    = ['column' => $usersTable . '.name', 'direction' => 'desc'];
        $this->assertEquals($expected, head($resultArray));

        Request::replace(['sort' => 'name', 'direction' => '']);
        $result = $this->user->scopeSortable($this->user->newQuery())->getQuery()->orders;
        $this->assertNull($result);

        Request::replace(['sort' => '', 'direction' => 'asc']);
        $result = $this->user->scopeSortable($this->user->newQuery())->getQuery()->orders;
        $this->assertNull($result);

        Request::replace(['sort' => '', 'direction' => '']);
        $result = $this->user->scopeSortable($this->user->newQuery())->getQuery()->orders;
        $this->assertNull($result);

        Request::replace(['sort' => 'name']);
        $result = $this->user->scopeSortable($this->user->newQuery())->getQuery()->orders;
        $this->assertNull($result);

        Request::replace(['sort' => '']);
        $result = $this->user->scopeSortable($this->user->newQuery())->getQuery()->orders;
        $this->assertNull($result);
    }

    public function testSortableWithDefaultAndWithoutRequestParameters(): void
    {
        $usersTable = $this->user->getTable();
        $default    = [
            'name' => 'desc',
        ];

        $resultArray = $this->user->scopeSortable($this->user->newQuery(), $default)->getQuery()->orders;
        $expected    = ['column' => $usersTable . '.name', 'direction' => 'desc'];
        $this->assertEquals($expected, head($resultArray));
    }

    public function testSortableQueryJoinBuilder(): void
    {
        $query         = $this->user->newQuery()->with(['profile']);
        $relation      = $query->getRelation('profile');
        $resultQuery   = $this->invokeMethod($this->user, 'queryJoinBuilder', [$query, $relation]);
        $expectedQuery = $this->user->newQuery()->select('users.*')->leftJoin('profiles', 'users.id', '=', 'profiles.user_id');
        $this->assertEquals($expectedQuery->toSql(), $resultQuery->toSql());

        $query         = $this->profile->newQuery()->with(['user']);
        $relation      = $query->getRelation('user');
        $resultQuery   = $this->invokeMethod($this->user, 'queryJoinBuilder', [$query, $relation]);
        $expectedQuery = $this->profile->newQuery()->select('profiles.*')->leftJoin('users', 'profiles.user_id', '=', 'users.id');
        $this->assertEquals($expectedQuery->toSql(), $resultQuery->toSql());

        $query         = $this->comment->newQuery()->with(['parent']);
        $relation      = $query->getRelation('parent');
        $resultQuery   = $this->invokeMethod($this->comment, 'queryJoinBuilder', [$query, $relation]);
        $expectedQuery = $this->comment->newQuery()->select('comments.*')
                                       ->leftJoin('comments as sortable_comments', 'comments.parent_id', '=', 'sortable_comments.id');
        $this->assertEquals($expectedQuery->toSql(), $resultQuery->toSql());
    }

    public function testSortableOverridingQueryOrderBuilder(): void
    {
        $sortParameters = ['sort' => 'address', 'direction' => 'desc'];
        $query          = $this->user->newQuery();
        $resultQuery    = $this->invokeMethod($this->user, 'queryOrderBuilder', [$query, $sortParameters]);
        $expectedQuery  = $this->user->newQuery()
                                        ->join('profiles', 'users.id', '=', 'profiles.user_id')
                                        ->orderBy('address', 'desc')
                                        ->select('users.*');

        $this->assertEquals($expectedQuery, $resultQuery);
    }

    public function testSortableOverridingQueryOrderBuilderOnRelation(): void
    {
        $sortParameters = ['sort' => 'profile.composite', 'direction' => 'desc'];
        $query          = $this->user->newQuery();

        $resultQuery = $this->invokeMethod($this->user, 'queryOrderBuilder', [$query, $sortParameters]);

        $expectedQuery = $this->user->newQuery()
                                    ->leftJoin('profiles', 'users.id', '=', 'profiles.user_id')
                                    ->orderBy('phone', 'desc')
                                    ->orderBy('address', 'desc')
                                    ->select('users.*');

        $this->assertEquals($expectedQuery, $resultQuery);
    }

    public function testSortableAs(): void
    {
        $sortParameters = ['sort' => 'nick_name', 'direction' => 'asc'];
        $query          = $this->user->newQuery()->select('name as nick_name');
        $resultQuery    = $this->invokeMethod($this->user, 'queryOrderBuilder', [$query, $sortParameters]);
        $expectedQuery  = $this->user->newQuery()->select('name as nick_name')->orderBy('nick_name', 'asc');

        $this->assertEquals($expectedQuery, $resultQuery);
    }

    public function testSortableQueryJoinBuilderThrowsException(): void
    {
        $this->expectException(SortableException::class);
        $this->expectExceptionCode(2);

        $query    = $this->user->newQuery();
        $relation = $query->getRelation('profiles');

        $this->invokeMethod($this->user, 'queryJoinBuilder', [$query, $relation]);
    }

    public function testSortingByUnsupportedRelationThrowsException(): void
    {
        $this->expectException(SortableException::class);
        $this->expectExceptionCode(2);

        $this->invokeMethod($this->user, 'queryOrderBuilder', [$this->user->newQuery(), ['sort' => 'profiles.phone', 'direction' => 'asc']]);
    }

    public function testSortingByUnknownRelationThrowsException(): void
    {
        $this->expectException(SortableException::class);
        $this->expectExceptionCode(1);

        $this->invokeMethod($this->user, 'queryOrderBuilder', [$this->user->newQuery(), ['sort' => 'missing.phone', 'direction' => 'asc']]);
    }

    public function testModelMethodsAreNotCalledAsRelations(): void
    {
        foreach (['delete', 'forceDelete', 'truncate', 'touch', 'notARelation', 'addressSortable'] as $method) {
            try {
                $this->invokeMethod($this->user, 'queryOrderBuilder', [$this->user->newQuery(), ['sort' => $method . '.id', 'direction' => 'asc']]);

                $this->fail("Method {$method}() was accepted as a relation.");
            } catch (SortableException $e) {
                $this->assertSame(1, $e->getCode(), $method);
            }
        }
    }

    public function testJoinKeepsExistingSelects(): void
    {
        $query = $this->user->newQuery()->withCount('profiles');

        $resultQuery = $this->invokeMethod($this->user, 'queryOrderBuilder', [$query, ['sort' => 'profile.phone', 'direction' => 'asc']]);
        $sql         = $resultQuery->toSql();

        $this->assertStringContainsString('"users".*', $sql);
        $this->assertStringContainsString('profiles_count', $sql);
        $this->assertStringContainsString('left join "profiles"', $sql);
        $this->assertStringContainsString('order by "profiles"."phone" asc', $sql);
    }

    public function testInvalidJoinTypeFallsBackToLeftJoin(): void
    {
        config()->set('sortable.join_type', 'crossJoinSub');

        $query = $this->user->newQuery();
        $relation = $query->getRelation('profile');

        $resultQuery = $this->invokeMethod($this->user, 'queryJoinBuilder', [$query, $relation]);

        $this->assertStringContainsString('left join "profiles"', $resultQuery->toSql());
    }

    public function testArrayRequestParametersAreIgnored(): void
    {
        Request::replace(['sort' => ['name'], 'direction' => 'asc']);
        $this->assertNull($this->user->scopeSortable($this->user->newQuery())->getQuery()->orders);

        Request::replace(['sort' => 'name', 'direction' => ['asc']]);
        $this->assertNull($this->user->scopeSortable($this->user->newQuery())->getQuery()->orders);
    }

    public function testDirectionIsCaseInsensitive(): void
    {
        Request::replace(['sort' => 'name', 'direction' => 'DESC']);

        $orders = $this->user->scopeSortable($this->user->newQuery())->getQuery()->orders;

        $this->assertEquals(['column' => 'users.name', 'direction' => 'desc'], head($orders));
    }

    public function testHiddenColumnsAreNotSortableWithSchemaFallback(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('password');
        });

        $account = new Account();

        Request::replace(['sort' => 'password', 'direction' => 'asc']);
        $this->assertNull($account->scopeSortable($account->newQuery())->getQuery()->orders);

        Request::replace(['sort' => 'name', 'direction' => 'asc']);
        $this->assertEquals(
            ['column' => 'accounts.name', 'direction' => 'asc'],
            head($account->scopeSortable($account->newQuery())->getQuery()->orders)
        );

        Request::replace(['sort' => 'missing', 'direction' => 'asc']);
        $this->assertNull($account->scopeSortable($account->newQuery())->getQuery()->orders);
    }

    public function testSortableWithDefaultUsesConfig(): void
    {
        $usersTable = $this->user->getTable();
        $default    = 'name';

        $resultArray = $this->user->scopeSortable($this->user->newQuery(), $default)->getQuery()->orders;
        $expected    = ['column' => $usersTable . '.name', 'direction' => $this->direction];
        $this->assertEquals($expected, head($resultArray));

        $default = ['name'];

        $resultArray = $this->user->scopeSortable($this->user->newQuery(), $default)->getQuery()->orders;
        $expected    = ['column' => $usersTable . '.name', 'direction' => $this->direction];
        $this->assertEquals($expected, head($resultArray));
    }

    public function testParseParameters(): void
    {
        $array       = [];
        $resultArray = $this->invokeMethod($this->user, 'parseParameters', [$array]);
        $expected    = [null, null];
        $this->assertEquals($expected, $resultArray);

        $array       = ['sort' => ''];
        $resultArray = $this->invokeMethod($this->user, 'parseParameters', [$array]);
        $expected    = [null, null];
        $this->assertEquals($expected, $resultArray);

        $array       = ['direction' => ''];
        $resultArray = $this->invokeMethod($this->user, 'parseParameters', [$array]);
        $expected    = [null, null];
        $this->assertEquals($expected, $resultArray);

        $array       = ['direction' => 'foo'];
        $resultArray = $this->invokeMethod($this->user, 'parseParameters', [$array]);
        $expected    = [null, null];
        $this->assertEquals($expected, $resultArray);

        $array       = ['sort' => 'foo', 'direction' => ''];
        $resultArray = $this->invokeMethod($this->user, 'parseParameters', [$array]);
        $expected    = ['foo', $this->direction];
        $this->assertEquals($expected, $resultArray);

        $array       = ['sort' => 'foo', 'direction' => 'desc'];
        $resultArray = $this->invokeMethod($this->user, 'parseParameters', [$array]);
        $expected    = ['foo', 'desc'];
        $this->assertEquals($expected, $resultArray);

        $array       = ['sort' => 'foo', 'direction' => 'asc'];
        $resultArray = $this->invokeMethod($this->user, 'parseParameters', [$array]);
        $expected    = ['foo', 'asc'];
        $this->assertEquals($expected, $resultArray);

        $array       = ['sort' => 'foo', 'direction' => 'bar'];
        $resultArray = $this->invokeMethod($this->user, 'parseParameters', [$array]);
        $expected    = ['foo', $this->direction];
        $this->assertEquals($expected, $resultArray);
    }

    public function testFormatToParameters(): void
    {
        $array       = [];
        $resultArray = $this->invokeMethod($this->user, 'formatToParameters', [$array]);
        $expected    = [];
        $this->assertEquals($expected, $resultArray);

        $array       = null;
        $resultArray = $this->invokeMethod($this->user, 'formatToParameters', [$array]);
        $expected    = [];
        $this->assertEquals($expected, $resultArray);

        $array       = 'foo';
        $resultArray = $this->invokeMethod($this->user, 'formatToParameters', [$array]);
        $expected    = ['sort' => 'foo', 'direction' => $this->direction];
        $this->assertEquals($expected, $resultArray);

        $array       = ['foo'];
        $resultArray = $this->invokeMethod($this->user, 'formatToParameters', [$array]);
        $expected    = ['sort' => 'foo', 'direction' => $this->direction];
        $this->assertEquals($expected, $resultArray);

        $array       = ['foo' => 'desc'];
        $resultArray = $this->invokeMethod($this->user, 'formatToParameters', [$array]);
        $expected    = ['sort' => 'foo', 'direction' => 'desc'];
        $this->assertEquals($expected, $resultArray);

        $array       = ['foo' => 'desc', 'bar' => 'asc'];
        $resultArray = $this->invokeMethod($this->user, 'formatToParameters', [$array]);
        $expected    = ['sort' => 'foo', 'direction' => 'desc'];
        $this->assertEquals($expected, $resultArray);
    }

    /**
     * Call protected/private method of a class.
     *
     * @param object &$object    Instantiated object that we will run method on.
     * @param string $methodName Method name to call
     * @param array  $parameters Array of parameters to pass into method.
     *
     * @return mixed Method return.
     * @throws \ReflectionException
     */
    /**
     * Call a protected method of the Sorter of the given model.
     */
    protected function invokeMethod(Model $model, string $methodName, array $parameters = [])
    {
        $object     = new Sorter($model);
        $reflection = new \ReflectionClass($object);
        $method     = $reflection->getMethod($methodName);
        return $method->invokeArgs($object, $parameters);
    }
}
