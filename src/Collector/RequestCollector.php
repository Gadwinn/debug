<?php

declare(strict_types=1);

namespace G\Debug\Collector;

use G\Debug\CollectorInterface;
use G\Debug\Html;
use G\Debug\Mask;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionMethod;

/**
 * Request and response: method, URI, headers, query, parsed body, cookies,
 * attributes, status.
 *
 * Sensitive values are masked (see Mask): every cookie value, the headers, query
 * parameters, body fields and attributes with a sensitive name, and the sensitive
 * parameters of the route and of the URLs found in the headers (Referer, Location).
 */
final class RequestCollector implements CollectorInterface
{
    public const NAME = 'request';

    public const LABEL = 'Request';

    private readonly Mask $mask;

    /**
     * @var array{
     *     method: string, uri: string, status: int, reason: string,
     *     requestHeaders: array<string, string>, query: array<array-key, mixed>, body: mixed,
     *     cookies: array<array-key, string>, attributes: array<array-key, mixed>,
     *     responseHeaders: array<string, string>
     * }|null
     */
    private ?array $data = null;

    /**
     * @param list<string> $extraSensitiveFields Name fragments to mask in addition to those of Mask.
     */
    public function __construct(array $extraSensitiveFields = [])
    {
        $this->mask = new Mask($extraSensitiveFields);
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function getLabel(): string
    {
        return self::LABEL;
    }

    public function reset(): void
    {
        $this->data = null;
    }

    public function collect(ServerRequestInterface $request, ResponseInterface $response): void
    {
        $uri = $request->getUri()->withQuery('')->withFragment('')->withUserInfo('');
        $body = $request->getParsedBody();
        $secrets = $this->routeSecrets($request);
        $this->data = [
            'method' => $request->getMethod(),
            'uri' => $this->mask->text((string) $uri, $secrets),
            'status' => $response->getStatusCode(),
            'reason' => $response->getReasonPhrase(),
            'requestHeaders' => $this->headers($request->getHeaders(), $secrets),
            'query' => $this->mask->values($request->getQueryParams()),
            'body' => is_array($body) ? $this->mask->values($body) : $body,
            'cookies' => array_map(static fn (): string => Mask::MASK, $request->getCookieParams()),
            'attributes' => $this->mask->values($request->getAttributes()),
            'responseHeaders' => $this->headers($response->getHeaders(), $secrets),
        ];
    }

    public function getSummary(): string
    {
        if ($this->data === null) {
            return '';
        }

        return $this->data['method'] . ' ' . $this->data['status'];
    }

    public function getPanel(): string
    {
        if ($this->data === null) {
            return '';
        }

        $data = $this->data;
        $body = $data['body'];

        return Html::section('Request', Html::keyValueTable([
            'Method' => $data['method'],
            'URI' => $data['uri'],
            'Status' => $data['status'] . ' ' . $data['reason'],
        ]))
            . Html::section('Request headers', Html::keyValueTable($data['requestHeaders']))
            . Html::section('Query', Html::keyValueTable($data['query']))
            . Html::section('Parsed body', is_array($body) ? Html::keyValueTable($body) : Html::keyValueTable(
                $body === null ? [] : ['Body' => $body],
            ))
            . Html::section('Cookies', Html::keyValueTable($data['cookies']))
            . Html::section('Attributes', Html::keyValueTable($data['attributes']))
            . Html::section('Response headers', Html::keyValueTable($data['responseHeaders']));
    }

    /**
     * @param array<array-key, array<string>> $headers
     * @param list<string> $secrets
     *
     * @return array<string, string>
     */
    private function headers(array $headers, array $secrets): array
    {
        $masked = [];
        foreach ($headers as $name => $values) {
            $name = (string) $name;
            $masked[$name] = $this->mask->isSensitive($name)
                ? Mask::MASK
                : $this->mask->text(implode(', ', $values), $secrets);
        }

        return $masked;
    }

    /**
     * Sensitive parameters of the matched route ("/reset/{token}"): they are part of the URI.
     *
     * @return list<string>
     */
    private function routeSecrets(ServerRequestInterface $request): array
    {
        $secrets = [];
        foreach ($request->getAttributes() as $attribute) {
            $params = is_object($attribute) ? self::params($attribute) : null;
            if (is_array($params)) {
                $secrets = [...$secrets, ...$this->mask->sensitiveValues($params)];
            }
        }

        return $secrets;
    }

    /**
     * Any attribute may have a method named getParams(): it is called only when it looks like
     * the one of a route.
     */
    private static function params(object $attribute): mixed
    {
        if (!method_exists($attribute, 'getParams')) {
            return null;
        }

        $method = new ReflectionMethod($attribute, 'getParams');

        return $method->isPublic() && $method->getNumberOfRequiredParameters() === 0
            ? $method->invoke($attribute)
            : null;
    }
}
