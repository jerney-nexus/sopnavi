<?php
declare(strict_types=1);

namespace Sopnavi\Site\Backend;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Backend\Routing\RouteResult;
use TYPO3\CMS\Core\Http\StreamFactory;

final readonly class DirectPublishErrors implements MiddlewareInterface
{
    public function __construct(private StreamFactory $streams) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $routing = $request->getAttribute('routing');
        if (!$routing instanceof RouteResult || $routing->getRouteName() !== 'ajax_workspace_dispatch') {
            return $handler->handle($request);
        }
        $calls = json_decode((string)$request->getBody(), true);
        $request->getBody()->rewind();
        if (isset($calls['method'])) {
            $calls = [$calls];
        }
        if (!is_array($calls) || !array_filter($calls, static fn($call): bool =>
            is_array($call) && ($call['method'] ?? '') === 'publishSingleRecord'
                && ($call['data'][0] ?? '') === 'tx_sopnavi_domain_model_document'
        )) {
            return $handler->handle($request);
        }
        $response = $handler->handle($request);
        if ($response->getStatusCode() !== 200) {
            return $response;
        }
        $results = json_decode((string)$response->getBody(), true);
        if (!is_array($results)) {
            return $response;
        }
        $failed = false;
        foreach ($calls as $index => $call) {
            if (!is_array($call) || ($call['method'] ?? '') !== 'publishSingleRecord'
                || ($call['data'][0] ?? '') !== 'tx_sopnavi_domain_model_document'
            ) {
                continue;
            }
            $error = $results[$index]['result']['error'] ?? null;
            if (is_string($error) && $error !== '') {
                $results[$index]['error'] = ['message' => strip_tags($error)];
                unset($results[$index]['result']);
                $failed = true;
            }
        }
        if (!$failed) {
            return $response;
        }
        return $response->withStatus(500)->withBody(
            $this->streams->createStream(json_encode($results, JSON_THROW_ON_ERROR))
        );
    }
}
