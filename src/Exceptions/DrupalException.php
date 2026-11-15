<?php

namespace Proteo\DrupalBackend\Exceptions;

use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * A failed interaction with the Drupal backend.
 *
 * In production, messages are generic on purpose: everything about the
 * upstream (URL, status, duration) lives in context() and so only reaches the
 * logs. Elsewhere the message carries that context and Laravel renders the
 * exception itself, so developers see the actual cause.
 */
abstract class DrupalException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $upstream  url, status, duration_ms, attempts
     */
    public function __construct(
        private readonly array $upstream = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($this->composeMessage(), 0, $previous);
    }

    abstract public function status(): int;

    abstract protected function publicMessage(): string;

    /**
     * @return array<string, string>
     */
    protected function headers(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->upstream;
    }

    /**
     * Returning false hands the exception back to Laravel's own rendering.
     */
    public function render(Request $request): Response|false
    {
        if (! self::inProduction()) {
            // A missing page is not a failure: keep the 404, but through Laravel's own page.
            return $this->status() === 404
                ? Container::getInstance()->make(ExceptionHandler::class)->render($request, new NotFoundHttpException($this->getMessage(), $this))
                : false;
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => $this->getMessage()], $this->status(), $this->headers());
        }

        // The project's own error page first, so a fresh app needs no views of its own.
        $view = view()->first(['errors.'.$this->status(), 'drupal::error'], ['status' => $this->status(), 'message' => $this->getMessage()])->name();

        return response()->view($view, ['status' => $this->status(), 'message' => $this->getMessage()], $this->status(), $this->headers());
    }

    private function composeMessage(): string
    {
        if (self::inProduction() || $this->upstream === []) {
            return $this->publicMessage();
        }

        return $this->publicMessage().' '.json_encode($this->upstream, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    /**
     * A visitor-facing message in the current locale. Without a booted application (plain unit tests)
     * it reads the package's English file directly.
     */
    protected static function translate(string $key): string
    {
        $app = Container::getInstance();

        return $app instanceof Application && $app->bound('translator')
            ? __("drupal::errors.$key")
            : (require __DIR__.'/../../resources/lang/en/errors.php')[$key];
    }

    /**
     * Without a booted application (plain unit tests) there is nothing to hide.
     */
    private static function inProduction(): bool
    {
        $app = Container::getInstance();

        return $app instanceof Application && $app->isProduction();
    }
}
