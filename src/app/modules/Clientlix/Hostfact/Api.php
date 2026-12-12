<?php

declare(strict_types=1);

namespace Clientlix\Mod\Clientlix\Hostfact;

use Clientlix\InformationException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;

/** HostFact's read-only API calls for the import snapshot. */
final class Api
{
    public const DEBTOR_NOT_FOUND = 404;

    private const ENDPOINT = '/Pro/apiv2/api.php';
    private const LISTS = ['debtor' => 'debtors', 'product' => 'products', 'hosting' => 'hosting', 'domain' => 'domains', 'subscription' => 'subscriptions', 'invoice' => 'invoices'];

    public readonly string $url;

    public function __construct(private readonly \Pimple\Container $di, string $url, #[\SensitiveParameter] private readonly string $key)
    {
        $url = rtrim(trim($url), '/');
        $parts = parse_url($url);
        if (filter_var($url, FILTER_VALIDATE_URL) === false || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InformationException('Enter the HostFact URL starting with https://.');
        }
        $this->url = str_ends_with($url, self::ENDPOINT) ? substr($url, 0, -strlen(self::ENDPOINT)) : $url;
    }

    /** @return array{0: list<array<string, mixed>>, 1: int} the rows and total */
    public function page(string $controller, int $offset = 0, int $limit = 1000): array
    {
        $reply = $this->call($controller, 'list', ['offset' => $offset, 'limit' => min($limit, 1000), 'sort' => 'Identifier', 'order' => 'ASC']);
        $rows = array_values($reply[self::LISTS[$controller]] ?? []);
        $total = (int) $reply['totalresults'];
        if ($rows === [] && $offset < $total) {
            throw new InformationException('HostFact returned no rows for :controller at offset :offset before the end of the list.', [':controller' => $controller, ':offset' => $offset]);
        }

        return [$rows, $total];
    }

    /** @return array<string, mixed> */
    public function one(string $controller, int $id): array
    {
        $reply = $this->call($controller, 'show', ['Identifier' => $id]);
        if (empty($reply[$controller])) {
            throw new InformationException('HostFact returned no :controller record for #:id.', [':controller' => $controller, ':id' => $id]);
        }

        return $reply[$controller];
    }

    /**
     * @param array<string, int|string> $params
     *
     * @return array<string, mixed>
     */
    private function call(string $controller, string $action, array $params): array
    {
        $hint = __trans('Check the URL, the API key and that this server\'s IP address is allowed in HostFact\'s API settings.');
        $body = http_build_query(['api_key' => $this->key, 'controller' => $controller, 'action' => $action] + $params);
        for ($attempt = 0; ; ++$attempt) {
            try {
                $response = $this->di['http_client']->request('POST', $this->url . self::ENDPOINT, [
                    'timeout' => 60,
                    'max_redirects' => 0,
                    'headers' => ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'],
                    'body' => $body,
                ]);
                $status = $response->getStatusCode();
                if ($attempt < 3 && in_array($status, [429, 502, 503, 504], true)) {
                    $response->cancel();
                    sleep(1 << $attempt);

                    continue;
                }
                $reply = json_decode($response->getContent(false), true);
            } catch (ExceptionInterface $e) {
                if ($e instanceof TimeoutExceptionInterface && $attempt < 3) {
                    sleep(1 << $attempt);

                    continue;
                }

                throw new InformationException('HostFact did not answer. :error :hint', [':error' => mb_substr($e->getMessage(), 0, 300), ':hint' => $hint], protected: true);
            }
            if ($status !== 200 || ($reply['status'] ?? '') !== 'success') {
                $error = (string) ($reply['errors'][0] ?? '');
                $missingDebtor = $status === 200 && ($reply['status'] ?? '') === 'error' && $controller === 'debtor' && $action === 'show'
                    && in_array(strtolower(rtrim(trim($error), '.')), ['debtor not found', 'debtor does not exist', 'debiteur niet gevonden', 'debiteur bestaat niet'], true);
                throw new InformationException('HostFact answered :status for :call. :error :hint', [
                    ':status' => $status, ':call' => $controller . '/' . $action,
                    ':error' => mb_substr($error, 0, 300), ':hint' => $hint,
                ], code: $missingDebtor ? self::DEBTOR_NOT_FOUND : 0, protected: true);
            }

            return $reply;
        }
    }
}
