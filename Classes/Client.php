<?php

declare(strict_types=1);

namespace T3Monitor\T3monitoringClient;

/*
 * This file is part of the t3monitoring_client extension for TYPO3 CMS.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 */
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use T3Monitor\T3monitoringClient\Provider\DataProviderInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class Client
{
    public function run(ServerRequestInterface $request): ResponseInterface
    {
        $settings = $this->getSettings();

        $response = GeneralUtility::makeInstance(Response::class);
        $error = $this->checkAccess($request);
        if ($error) {
            $response = $response->withStatus(403);
            if (!empty($settings['enableDebugForErrors'])) {
                $response->getBody()->write($error);
            }
            return $response;
        }

        Bootstrap::loadExtTables();

        $data = $this->collectData($request);
        $data = $this->utf8Converter($data);

        // Generate json
        if ($output = json_encode($data, JSON_THROW_ON_ERROR)) {
            $response = $response->withHeader('Content-Type', 'application/json; charset=utf-8');
            $response->getBody()->write($output);
        } else {
            $response = $response->withStatus(403);
            if (!empty($settings['enableDebugForErrors'])) {
                $response->getBody()->write('ERROR: Problems while encoding Json');
            }
        }
        return $response;
    }

    /**
     * Convert array to UTF-8
     *
     * @param string[] $array
     */
    protected function utf8Converter(array $array): array
    {
        array_walk_recursive($array, function (&$item) {
            if ($item instanceof \BackedEnum) {
                $item = $item->value;
            } elseif ($item instanceof \UnitEnum) {
                $item = $item->name;
            }
            if (!is_string($item)) {
                return;
            }
            if (!mb_detect_encoding($item, 'utf-8', true)) {
                $item = mb_convert_encoding($item, 'UTF-8', 'ISO-8859-1');
            }
        });

        return $array;
    }

    /**
     * @return array{
     *     error?: string,
     *     core?: array<non-empty-string, int|string>,
     *     extensions?: array<non-empty-string, array>,
     *     extra?: array,
     *   }
     */
    protected function collectData(ServerRequestInterface $request): array
    {
        $data = [];
        /** @var class-string<DataProviderInterface>[] $classes */
        $classes = (array)$GLOBALS['TYPO3_CONF_VARS']['EXT']['t3monitoring_client']['provider'] ?? [];

        if (empty($classes)) {
            $data['error'] = 'No providers';
        } else {
            // Some extensions fiddle around with middlewares and already set the request to GLOBALS.
            // This kills the Core's extension listing, which relies on Extbase's configuration.
            // Since this request is a frontend request (we're in eID context), the Extbase configuration
            // starts handling TypoScript stuff, which is not there.
            // Removing this global request fixes that non-intended behavior.
            unset($GLOBALS['TYPO3_REQUEST']);
            foreach ($classes as $class) {
                /** @var DataProviderInterface $call */
                $call = GeneralUtility::makeInstance($class, $request);
                if (!$call instanceof DataProviderInterface) {
                    $data['error'] = sprintf('The class "%s" does not implement DataProviderInterface!', $class);
                    return $data;
                }
                $data = $call->get($data);
            }
        }
        return $data;
    }

    /**
     * Check if access is allowed to the endpoint
     */
    protected function checkAccess(ServerRequestInterface $request): string
    {
        $settings = $this->getSettings();

        // secret
        if (!empty($settings['secret']) && strlen($settings['secret']) >= 5) {
            $secret = $request->getQueryParams()['secret'] ?? '';
            if ($secret !== $settings['secret']) {
                return sprintf('Secret wrong, provided was "%s"', $secret);
            }
        } else {
            return 'No secret or too small secret defined';
        }

        if (empty($settings['allowedIps'])) {
            return 'No allowed ips defined';
        }
        $remoteIp = $request->getAttribute('normalizedParams')->getRemoteAddress();
        if (!GeneralUtility::cmpIP($remoteIp, $settings['allowedIps'])) {
            return sprintf('IP comparison failed, remote IP: %s!', $remoteIp);
        }

        return '';
    }

    protected function getSettings(): array
    {
        $configuration = [];
        try {
            $extensionConfiguration = GeneralUtility::makeInstance(ExtensionConfiguration::class);
            $configuration = $extensionConfiguration->get('t3monitoring_client');
        } catch (\Exception) {
            // do nothing
        }

        return $configuration;
    }
}
