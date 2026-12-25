<?php

declare(strict_types=1);

namespace G\Router;

use Psr\Http\Message\RequestInterface;
use G\Router\Route\{Route, RouteInterface};
use G\Router\Exception\{MethodNotAllowedException, NotFoundException, RouterException};

class Router extends AbstractRouter
{
    /**
     * @var array<string,RouteInterface>
     */
    protected array $routes = [];

    /**
     * Path templates (as given to map(), group prefix included) by route hash.
     *
     * @var array<string,string>
     */
    protected array $templates = [];

    protected string $prefixPath = '';

    /**
     * Path the application is served under (no trailing slash), '' at the web root.
     */
    protected string $basePath = '';

    protected string $prefixName = '';

    /**
     * Regex of each parameter by route hash.
     *
     * @var array<string,array<string,string>>
     */
    protected array $paramPatterns = [];

    /**
     * @var array<string>
     */
    protected array $allowedMethods = [
        'GET',
        'POST',
        'PUT',
        'PATCH',
        'DELETE',
        'CONNECT',
        'HEAD',
        'OPTIONS',
        'TRACE'
    ];

    /**
     * @var array<string,string>
     */
    protected array $patterns = [
        'i' => '\d+', // Integer : alias Digits
        'd' => '\d+', // Digits
        'h' => '[0-9a-fA-F]+', // Hexadecimal
        's' => '[\w\-]+', // Slug : letters, digits, underscores or hyphens
        '*' => '[^\/]+', // Whole parameter
        '**' => '(?s:.+)', // Trailing parameters
    ];

    /**
     * A parameter is `{name}` or `{name:pattern}`; the pattern may contain
     * balanced braces (quantifiers) and escaped characters.
     *
     * @example '/{id:i}/{slug}/{year:[0-9]{4}}/{custom:[a-z\-]+-[0-9]+}'
     *       => '/(?P<id>\d+)/(?P<slug>[^\/]+)/(?P<year>[0-9]{4})/(?P<custom>[a-z\-]+-[0-9]+)'
     */
    protected const string REGEX_PARAM = '/\{([a-z_]\w*)(?::((?:[^{}\\\\]|\\\\.|\{(?2)\})*))?\}/i';
    protected const string REGEX_NAME = '/^[\w\'`#$%&*+.^|~!-]+$/';
    protected const string REGEX_UNESCAPED_DELIMITER = '/(?<!\\\\)((?:\\\\\\\\)*)#/';
    protected const string REGEX_DOT_SEGMENT = '#(?:^|[/\\\\\0])\.{1,2}(?:[/\\\\\0]|$)#D';
    protected const string REGEX_ENCODED_SLASH = '/%2F/i';
    protected const string REGEX_NOT_PATH = '#[^\w\-.~!$&\'()*+,;=:@/]#';
    /** Stands for an encoded slash (%2F) in a decoded path, where a real NUL is refused */
    protected const string ENCODED_SLASH = "\0";
    protected const string DEFAULT_PATTERN = '*';
    protected const string ROOT_PATH = '/';
    protected const string METHOD_GET = 'GET';
    protected const string METHOD_HEAD = 'HEAD';

    /**
     * @param class-string<RouteInterface> $routeClass Class name of RouteInterface implementation
     *
     * @throws RouterException
     */
    public function __construct(
        protected readonly string $routeClass = Route::class
    ) {
        if (!is_subclass_of($routeClass, RouteInterface::class)) {
            throw new RouterException('Route class must implement RouteInterface');
        }
    }

    #[\Override]
    public function getAllowedMethods(): array
    {
        return $this->allowedMethods;
    }

    #[\Override]
    public function addAllowedMethod(string $method): static
    {
        $method = strtoupper(trim($method));

        if (in_array($method, $this->allowedMethods, true)) {
            throw new RouterException('Method (' . $method . ') already exists');
        }

        if (!preg_match(self::REGEX_NAME, $method)) {
            throw new RouterException('Method (' . $method . ') not valid');
        }

        $this->allowedMethods[] = $method;

        return $this;
    }

    #[\Override]
    public function getBasePath(): string
    {
        return $this->basePath;
    }

    #[\Override]
    public function setBasePath(string $basePath): static
    {
        $basePath = trim($basePath, '/');
        $this->basePath = $basePath !== '' ? '/' . $basePath : '';

        return $this;
    }

    #[\Override]
    public function getPatterns(): array
    {
        return $this->patterns;
    }

    #[\Override]
    public function addPattern(string $alias, string $regex): static
    {
        if (isset($this->patterns[$alias])) {
            throw new RouterException('Alias (' . $alias . ') already exists');
        }

        if (!preg_match(self::REGEX_NAME, $alias)) {
            throw new RouterException('Alias (' . $alias . ') not valid');
        }

        if (@preg_match('#' . $this->escapeDelimiter($regex) . '#', '') === false) {
            throw new RouterException('Regex (' . $regex . ') not valid');
        }

        $this->patterns[$alias] = $regex;

        return $this;
    }

    /**
     * The path is compared once decoded: "/caf%C3%A9" and "/%61dmin" are "/café" and "/admin". An
     * encoded slash (%2F) is accepted only by a parameter whose pattern accepts slashes. A path with
     * a "." or ".." segment, or a NUL byte, matches nothing: no browser sends it.
     *
     * A HEAD request gets the route that GET would get, unless a HEAD route is mapped on the same
     * path (RFC 9110 §9.3.2).
     */
    #[\Override]
    public function match(RequestInterface $request): RouteInterface
    {
        $requestMethod = strtoupper($request->getMethod());

        $requestPath = $this->decodePath($request->getUri()->getPath());
        $requestPath = $requestPath !== null ? $this->stripBasePath($requestPath) : null;
        if ($requestPath === null) {
            throw new NotFoundException('Route not found', 404);
        }

        $matched = null;
        /** @var array<string,array{RouteInterface,array<string,string>}> $headRoutes HEAD routes by path */
        $headRoutes = [];
        /** @var array<string> $pathAllowedMethods Methods allowed for the matched path (for 405 Allow header) */
        $pathAllowedMethods = [];

        foreach ($this->routes as $hash => $route) {
            if (!preg_match('#^' . $route->getPath() . '$#D', $requestPath, $matches)) {
                continue;
            }

            $params = $this->extractParams($hash, $matches);
            if ($params === null) {
                continue;
            }

            $routeMethod = strtoupper($route->getMethod());
            $pathAllowedMethods[] = $routeMethod;

            if ($requestMethod === self::METHOD_HEAD) {
                if ($routeMethod === self::METHOD_GET) {
                    $matched ??= [$route, $params];
                } elseif ($routeMethod === self::METHOD_HEAD) {
                    $headRoutes[$route->getPath()] ??= [$route, $params];
                }
            } elseif ($routeMethod === $requestMethod) {
                $matched = [$route, $params];
                break;
            }
        }

        // The GET route found for a HEAD request only gives way to a HEAD route of the same path
        $matched = $matched !== null
            ? $headRoutes[$matched[0]->getPath()] ?? $matched
            : array_values($headRoutes)[0] ?? null;

        if ($matched === null && $pathAllowedMethods !== []) {
            if (in_array(self::METHOD_GET, $pathAllowedMethods, true)) {
                $pathAllowedMethods[] = self::METHOD_HEAD;
            }

            throw new MethodNotAllowedException(
                'Method not allowed',
                405,
                array_values(array_unique($pathAllowedMethods))
            );
        }

        if ($matched === null) {
            throw new NotFoundException('Route not found', 404);
        }

        // The registered route is left untouched: each match gets its own copy.
        return (clone $matched[0])->setParams($matched[1]);
    }

    /**
     * @param string $name
     *
     * @return ?RouteInterface
     */
    #[\Override]
    public function matchByName(string $name): ?RouteInterface
    {
        $hash = $this->findHashByName($name);

        return $hash !== null ? $this->routes[$hash] : null;
    }

    /**
     * Parameters that are not part of the path are appended as a query string.
     *
     * @param ?string $name
     * @param array<string,mixed> $params
     *
     * @return string
     *
     * @throws RouterException When the route is unknown, a path parameter is missing or invalid, or
     * the result would leave the site ("//host") or its directory ("..")
     */
    #[\Override]
    public function url(?string $name, array $params = []): string
    {
        $hash = $name !== null ? $this->findHashByName($name) : null;
        if ($hash === null) {
            throw new RouterException('Route (' . $name . ') not found');
        }

        $path = $this->encodePath($this->basePath);
        $offset = 0;
        $template = $this->templates[$hash];

        preg_match_all(self::REGEX_PARAM, $template, $placeholders, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($placeholders as $placeholder) {
            [$text, $position] = $placeholder[0];
            $param = $placeholder[1][0];
            $value = $params[$param] ?? '';
            $value = is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';

            if ($value === '') {
                throw new RouterException('Route (' . $name . '): parameter (' . $param . ') is missing');
            }

            $pattern = $this->escapeDelimiter($this->resolvePattern($placeholder[2][0] ?? ''));
            if (!preg_match('#^(?:' . $pattern . ')$#D', $value)) {
                throw new RouterException(
                    'Route (' . $name . '): parameter (' . $param . ') does not accept the value (' . $value . ')'
                );
            }

            // Slashes are kept so that a trailing parameter ({rest:**}) stays a path.
            $path .= $this->encodePath(substr($template, $offset, $position - $offset))
                . implode('/', array_map('rawurlencode', explode('/', $value)));
            $offset = $position + strlen($text);
            unset($params[$param]);
        }

        $path .= $this->encodePath(substr($template, $offset));

        if (str_starts_with($path, '//') || preg_match(self::REGEX_DOT_SEGMENT, rawurldecode($path))) {
            throw new RouterException('Route (' . $name . '): unsafe path (' . $path . ')');
        }

        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        return $query !== '' ? $path . '?' . $query : $path;
    }

    #[\Override]
    public function getRoutes(): array
    {
        return $this->routes;
    }

    #[\Override]
    public function group(string $prefixPath, callable $callback, array $options = []): static
    {
        $previousPrefixPath = $this->prefixPath;
        $previousPrefixName = $this->prefixName;
        $this->prefixPath .= $prefixPath;
        $this->prefixName .= isset($options['name']) && is_string($options['name']) ? $options['name'] : '';

        try {
            $callback($this);
        } finally {
            $this->prefixPath = $previousPrefixPath;
            $this->prefixName = $previousPrefixName;
        }

        return $this;
    }

    #[\Override]
    public function map(
        array|string $method,
        string $path,
        callable|array|string $target,
        array $options = []
    ): static {
        $template = $this->prefixPath . $path;
        $template = $template !== '' ? $template : self::ROOT_PATH;
        $path = $this->convertPathToRegex($template);
        if (@preg_match('#^' . $path . '$#', '') === false) {
            throw new RouterException('Path (' . $template . ') not valid');
        }

        if (!empty($options['name']) && is_string($options['name'])) {
            $options['name'] = $this->prefixName . $options['name'];
        }

        foreach ((array) $method as $m) {
            $m = strtoupper($m);

            if (!in_array($m, $this->allowedMethods, true)) {
                throw new RouterException('Method (' . $m . ') not allowed');
            }

            $hash = $this->generateRouteHash($m, $path);
            if (isset($this->routes[$hash])) {
                throw new RouterException('Route already exists');
            }

            $this->routes[$hash] = new $this->routeClass($m, $path, $target, $options);
            $this->templates[$hash] = $template;
            $this->paramPatterns[$hash] = $this->extractPatterns($template);
        }
        return $this;
    }

    #[\Override]
    public function unmap(array|string $method, string $path): static
    {
        $template = $this->prefixPath . $path;
        $path = $this->convertPathToRegex($template !== '' ? $template : self::ROOT_PATH);

        foreach ((array) $method as $m) {
            $hash = $this->generateRouteHash(strtoupper($m), $path);

            unset($this->routes[$hash], $this->templates[$hash], $this->paramPatterns[$hash]);
        }

        return $this;
    }

    #[\Override]
    public function unmapByName(string $name): static
    {
        foreach ($this->routes as $hash => $route) {
            if ($route->getOption('name') === $name) {
                unset($this->routes[$hash], $this->templates[$hash], $this->paramPatterns[$hash]);
            }
        }

        return $this;
    }

    /* --- */

    /**
     * Converts a path template to a regex: parameters become named groups,
     * everything else is matched literally, once decoded.
     *
     * @param string $path
     *
     * @return string
     *
     * @throws RouterException When a brace is not part of a valid parameter
     */
    protected function convertPathToRegex(string $path): string
    {
        $regex = '';
        $offset = 0;

        preg_match_all(self::REGEX_PARAM, $path, $params, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($params as $param) {
            [$placeholder, $position] = $param[0];
            $pattern = $this->escapeDelimiter($this->resolvePattern($param[2][0] ?? ''));

            if (@preg_match('#' . $pattern . '#', '') === false) {
                throw new RouterException('Path (' . $path . ') not valid: malformed pattern');
            }

            $regex .= $this->quoteLiteral(substr($path, $offset, $position - $offset), $path)
                . '(?P<' . $param[1][0] . '>' . $pattern . ')';
            $offset = $position + strlen($placeholder);
        }

        return $regex . $this->quoteLiteral(substr($path, $offset), $path);
    }

    /**
     * @throws RouterException When the literal holds a brace: a misspelled parameter would become a
     * route which never matches (a real brace is written %7B or %7D)
     */
    protected function quoteLiteral(string $literal, string $path): string
    {
        if (strpbrk($literal, '{}') !== false) {
            throw new RouterException('Path (' . $path . ') not valid: malformed parameter');
        }

        return preg_quote(rawurldecode($literal), '#');
    }

    /**
     * @return array<string,string> Regex by parameter name
     */
    protected function extractPatterns(string $template): array
    {
        preg_match_all(self::REGEX_PARAM, $template, $params, PREG_SET_ORDER);

        $patterns = [];
        foreach ($params as $param) {
            $patterns[$param[1]] = '#^(?:' . $this->escapeDelimiter($this->resolvePattern($param[2] ?? '')) . ')$#D';
        }

        return $patterns;
    }

    /**
     * Returns the final value of the parameters, each one being checked on its own: the value given
     * to the application always satisfies its pattern, as in url().
     *
     * @param array<int|string,string> $matches
     *
     * @return array<string,string>|null Null when a value is not acceptable
     */
    protected function extractParams(string $hash, array $matches): ?array
    {
        $params = [];
        foreach ($this->paramPatterns[$hash] as $name => $pattern) {
            $value = strtr($matches[$name] ?? '', self::ENCODED_SLASH, '/');
            if (!preg_match($pattern, $value, $groups)) {
                return null;
            }

            // With the groups named by the pattern itself
            $params[$name] = $value;
            $params += array_filter($groups, is_string(...), ARRAY_FILTER_USE_KEY);
        }

        return $params;
    }

    /**
     * Decodes a request path; an encoded slash becomes ENCODED_SLASH.
     *
     * @return ?string Null when the path is dangerous (NUL byte, "." or ".." segment)
     */
    protected function decodePath(string $path): ?string
    {
        if (str_contains($path, '%')) {
            if (str_contains($path, '%00')) {
                return null;
            }

            $path = rawurldecode((string) preg_replace(self::REGEX_ENCODED_SLASH, '%00', $path));
        }

        return preg_match(self::REGEX_DOT_SEGMENT, $path) === 0 ? $path : null;
    }

    /**
     * Encodes the literal part of a path, already encoded or not.
     */
    protected function encodePath(string $path): string
    {
        return (string) preg_replace_callback(
            self::REGEX_NOT_PATH,
            static fn (array $match): string => rawurlencode($match[0]),
            rawurldecode($path)
        );
    }

    /**
     * Removes the base path from a decoded request path; an empty path is the root.
     *
     * @return ?string Null when the path is outside the base path
     */
    protected function stripBasePath(string $path): ?string
    {
        $basePath = rawurldecode($this->basePath);

        if ($path === $basePath) {
            return self::ROOT_PATH;
        }

        return str_starts_with($path, $basePath . '/') ? substr($path, strlen($basePath)) : null;
    }

    /**
     * Returns the regex of a parameter pattern: an alias, an inline regex, or
     * the default pattern when empty.
     */
    protected function resolvePattern(string $pattern): string
    {
        $pattern = $pattern !== '' ? $pattern : self::DEFAULT_PATTERN;

        return $this->patterns[$pattern] ?? $pattern;
    }

    /**
     * Escapes the regex delimiter (#) wherever it is not already escaped.
     */
    protected function escapeDelimiter(string $regex): string
    {
        return preg_replace(self::REGEX_UNESCAPED_DELIMITER, '$1\\#', $regex) ?? $regex;
    }

    protected function findHashByName(string $name): ?string
    {
        foreach ($this->routes as $hash => $route) {
            if ($route->getOption('name') === $name) {
                return $hash;
            }
        }

        return null;
    }

    /**
     * @param string $method
     * @param string $path
     *
     * @return string
     */
    protected function generateRouteHash(string $method, string $path): string
    {
        return sha1("$method $path");
    }
}
