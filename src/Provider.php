<?php

namespace Akaunting\Sortable;

use Akaunting\Sortable\View\Components\SortableLink;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Compilers\BladeCompiler;

class Provider extends ServiceProvider
{
    /**
     * Register the application services.
     *
     * @return void
     */
    public function register()
    {
        $this->mergeConfigFrom(__DIR__ . '/Config/sortable.php', 'sortable');
    }

    /**
     * Bootstrap the application services.
     *
     * @return void
     */
    public function boot()
    {
        $this->publishes([
            __DIR__ . '/Config/sortable.php' => config_path('sortable.php'),
        ], 'sortable');

        $this->registerBladeDirectives();
        $this->registerBladeComponents();
        $this->registerMacros();
    }

    /**
     * @return void
     */
    public function registerBladeDirectives()
    {
        $this->callAfterResolving('blade.compiler', function (BladeCompiler $compiler) {
            $compiler->directive('sortablelink', function ($expression) {
                $expression = trim((string) $expression);

                if ($expression === '') {
                    throw new \InvalidArgumentException('The @sortablelink directive requires at least a column argument.');
                }

                $expression = ($expression[0] === '(') ? substr($expression, 1, -1) : $expression;

                return "<?php echo \Akaunting\Sortable\Support\SortableLink::render(array ({$expression}));?>";
            });
        });
    }

    /**
     * @return void
     */
    public function registerBladeComponents()
    {
        Blade::component('sortablelink', SortableLink::class);
    }

    /**
     * @return void
     */
    public function registerMacros()
    {
        // Kept for backward compatibility, the package itself uses Request::filled() now
        if (Request::hasMacro('allFilled')) {
            return;
        }

        Request::macro('allFilled', function (array $keys) {
            foreach ($keys as $key) {
                if (! $this->filled($key)) {
                    return false;
                }
            }

            return true;
        });
    }
}
