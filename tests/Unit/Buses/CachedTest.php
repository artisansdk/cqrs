<?php

declare(strict_types=1);

namespace ArtisanSdk\CQRS\Tests\Unit\Buses;

use ArrayObject;
use ArtisanSdk\Contract\{Cacheable as Contract, Invokable, Runnable};
use ArtisanSdk\CQRS\{Builder, Dispatcher};
use ArtisanSdk\CQRS\Buses\Cached;
use ArtisanSdk\CQRS\Command;
use ArtisanSdk\CQRS\Tests\Fakes\Queries\{Cacheable, Query as BaseQuery};
use ArtisanSdk\CQRS\Tests\TestCase;
use BadMethodCallException;
use Closure;
use Illuminate\Cache\{ArrayStore, Repository};
use Mockery;
use Mockery\MockInterface;
use RuntimeException;

class CachedTest extends TestCase
{
    public function test_is_invokable()
    {
        $query = new Cacheable;
        $cached = new Cached($query, new Dispatcher($this->app));

        $this->assertInstanceOf(Contract::class, $query, 'A cacheable query must implement the '.Contract::class.' interface.');
        $this->assertInstanceOf(Invokable::class, $cached, 'An evented query must implement the '.Invokable::class.' interface.');
        $this->assertInstanceOf(Runnable::class, $cached, 'An evented query must implement the '.Runnable::class.' interface.');
        $this->assertSame($cached->run(), $cached(), 'When an evented query is invoked it should run the query.');
        $this->assertSame($cached->run(), $query(), 'When an evented query is invoked it should run the query.');
    }

    public function test_cache_has_ttl()
    {
        $driver = $this->app->make(Repository::class);

        $query = new Cacheable;

        $query->ttl = 30;

        $query->tags = 'foo';

        $cached = new Builder(new Cached($query, new Dispatcher($this->app), $driver));

        $this->assertEquals($query->ttl, 30);

        $cached->ttl(60);

        $this->assertEquals(60, $query->ttl);

        // The following are not needed for this test
        $cached->cached();
        $cached->cache();
        $cached->nocache();
        $cached->fresh();
        $cached->refresh();
        $cached->invalidate();
        $cached->bust();
    }

    public function test_invalidate_throws_exception_when_no_tags_are_present()
    {
        $driver = $this->app->make(Repository::class);

        $query = new Cacheable;

        $this->expectException(RuntimeException::class);

        $cached = new Cached($query, new Dispatcher($this->app), $driver);

        $cached->invalidate();
    }

    public function test_cache_calls_put_when_misses()
    {
        $driver = Mockery::mock($this->app->make(Repository::class), function (MockInterface $mock) {

            $mock->makePartial()
                ->shouldReceive('has')
                ->once()
                ->andReturn(false);

            $mock->shouldReceive('put');
        });

        $query = new Cacheable;
        $cached = new Cached($query, new Dispatcher($this->app), $driver);

        $this->assertEquals('foo', $cached->get());
    }

    public function test_cache_gets_value_when_cache_has_value()
    {
        $driver = Mockery::mock($this->app->make(Repository::class), function (MockInterface $mock) {

            $mock->makePartial()
                ->shouldReceive('has')
                ->twice()
                ->andReturn(true);

            $mock->shouldReceive('get')
                ->twice()
                ->andReturn('foo');

            $mock->shouldNotReceive('put');
        });

        $query = new Cacheable;
        $cached = new Cached($query, new Dispatcher($this->app), $driver);

        $this->assertEquals('foo', $cached->get());

        $cached->key('foo');
        $cached->subKey('bar');
        $cached->paginate();
    }

    public function test_cache_calls_forever_when_query_is_cached_forever()
    {
        $driver = Mockery::mock($this->app->make(Repository::class), function (MockInterface $mock) {

            $mock->makePartial()
                ->shouldReceive('has')
                ->once()
                ->andReturn(false);

            $mock->shouldReceive('forever')
                ->once()
                ->andReturn(true);
        });

        $query = new Cacheable;

        $query->forever = true;

        $cached = new Cached($query, new Dispatcher($this->app), $driver);

        $this->assertEquals(true, $cached->forever());

        $cached->forever(true);

        $this->assertEquals('foo', $cached->get());
    }

    public function test_attempt_to_call_bust_throws_exception_when_not_instance_of_cachable()
    {
        $cached = (new Dispatcher($this->app))->query(new BaseQuery);

        $this->expectException(BadMethodCallException::class);

        $cached->bust();
    }

    public function test_dispatcher_makes_cachable_query_when_base_implements_cacheable()
    {
        $query = new Cacheable;
        $cached = (new Dispatcher($this->app))->query($query);

        $this->assertSame($cached->run(), $query->get());
    }

    public function test_nested_queries_are_only_uncached_within_an_uncached_query()
    {
        [$make, $runs] = $this->nestedQueries();

        $make('parent')->fresh();
        $make('parent')->fresh();
        $this->assertSame(['parent' => 2, 'child' => 2, 'grandchild' => 2], $runs->getArrayCopy(), 'Every nested query should be uncached.');

        $make('child')->get();
        $make('child')->get();
        $this->assertSame(['parent' => 2, 'child' => 3, 'grandchild' => 3], $runs->getArrayCopy(), 'Queries ran afterwards should be cached.');

        $make('parent')->get();
        $this->assertSame(['parent' => 3, 'child' => 3, 'grandchild' => 3], $runs->getArrayCopy(), 'Queries nested in a cached query should be cached.');
    }

    public function test_siblings_of_a_nested_uncached_query_are_cached()
    {
        [$make, $runs] = $this->nestedQueries();

        $make('grandchild')->get();
        $this->cached(function () use ($make) {
            $make('child')->fresh();
            $make('grandchild')->get();
        })->get();

        $this->assertSame(['parent' => 0, 'child' => 1, 'grandchild' => 2], $runs->getArrayCopy());
    }

    public function test_nested_queries_remain_uncached_after_a_nested_query_completes()
    {
        [$make, $runs] = $this->nestedQueries();

        $this->cached(function () use ($make) {
            $make('child')->fresh();
            $make('child')->cache()->get();
            $make('child')->get();
        })->fresh();

        $this->assertSame(['parent' => 0, 'child' => 3, 'grandchild' => 3], $runs->getArrayCopy());
    }

    public function test_queries_are_cached_again_after_an_uncached_query_throws()
    {
        $query = $this->cached(fn () => throw new RuntimeException('Failed.'));

        try {
            $query->fresh();
            $this->fail('The exception should have been thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Failed.', $exception->getMessage());
        }

        $this->assertTrue($this->cached(fn () => true)->cached());
    }

    public function test_commands_nested_in_an_uncached_query_still_invalidate_tags()
    {
        $command = $this->taggable(fn () => true);

        $this->cached(fn () => $command->run())->fresh();

        $this->assertSame(1, $command->invalidated);
    }

    public function test_uncached_commands_do_not_uncache_nested_queries()
    {
        [$make, $runs] = $this->nestedQueries();

        $command = $this->taggable(fn () => $make('grandchild')->get());
        $command->nocache()->run();
        $command->nocache()->run();

        $this->assertSame(0, $command->invalidated);
        $this->assertSame(1, $runs['grandchild']);
    }

    /**
     * Make a cached query from a closure.
     */
    protected function cached(Closure $callback, string $key = 'query', ?Repository $driver = null): Cached
    {
        $query = new class($callback) extends Cacheable
        {
            public $ttl = 60;

            public $key;

            public function __construct(protected Closure $callback) {}

            public function run()
            {
                return ($this->callback)();
            }
        };
        $query->key = $key;

        return new Cached($query, new Dispatcher($this->app), $driver ?? new Repository(new ArrayStore));
    }

    /**
     * Make a factory for queries that are nested in each other and the count of how often each ran.
     */
    protected function nestedQueries(): array
    {
        $driver = new Repository(new ArrayStore);
        $runs = new ArrayObject(['parent' => 0, 'child' => 0, 'grandchild' => 0]);
        $nested = ['parent' => 'child', 'child' => 'grandchild', 'grandchild' => null];

        $make = function (string $name) use (&$make, $driver, $runs, $nested) {
            return $this->cached(function () use (&$make, $name, $runs, $nested) {
                $runs[$name]++;

                return $nested[$name] ? $make($nested[$name])->get() : 'foo';
            }, $name, $driver);
        };

        return [$make, $runs];
    }

    /**
     * Make a taggable command from a closure which counts how often its tags are invalidated.
     */
    protected function taggable(Closure $callback): Cached
    {
        $command = new class($callback) extends Command
        {
            public function __construct(protected Closure $callback) {}

            public function run()
            {
                return ($this->callback)();
            }
        };

        return new class($command, new Dispatcher($this->app)) extends Cached
        {
            public int $invalidated = 0;

            public function invalidate(): self
            {
                $this->invalidated++;

                return $this;
            }
        };
    }
}
