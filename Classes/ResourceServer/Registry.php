<?php

declare(strict_types=1);

/*
 * This file is part of the package mfd/typo3-fal-checker.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace Mfc\OAuth2\ResourceServer;

use Mfc\OAuth2\Exceptions\InvalidResourceServerException;
use Mfc\OAuth2\Exceptions\NotRegisteredException;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class Registry
{
    /**
     * Registered Resource Servers
     */
    private static array $registry = [];

    /**
     * Registers a new ResourceServer for use within the Login Service
     *
     * @param string $identifier Identifier the ResourceServer is referenced by
     * @param string $title Title that is displayed on the login screen
     * @param string $className Implenting class
     * @param array $options Array of options for the ResourceServer. Optional "displayName": name of this provider
     *                       in the backend (e.g. "Company SSO"). Defaults to the generic name of the implementation.
     *
     * @throws InvalidResourceServerException
     */
    public static function addServer(
        string $identifier,
        string $title,
        string $className,
        array $options
    ): void {
        if (!is_subclass_of($className, ResourceServerInterface::class)) {
            $message = sprintf(
                '"%s" does not implement "%s" and is therefor invalid',
                $className,
                ResourceServerInterface::class
            );
            throw new InvalidResourceServerException($message, 1558815163);
        }

        $options = self::normalizeOptionsArray($options, $identifier);

        self::$registry[$identifier] = [
            'className' => $className,
            'instance' => null,
            'linkInstance' => null,
            'options' => $options,
            'enabled' => $options['enabled'],
            'title' => $title,
            'displayName' => self::resolveDisplayName($options, $className, $title, $identifier),
        ];
    }

    /**
     * Gets an instance of $identifier from registry
     */
    public static function getResourceServerInstance(string $identifier, bool $linkMode = false): AbstractResourceServer
    {
        if (!array_key_exists($identifier, self::$registry)) {
            $message = sprintf('"%s" has not been registered as a ResourceServer', $identifier);
            throw new NotRegisteredException($message, 1558815703);
        }

        $entry = &self::$registry[$identifier];
        if (!$entry['enabled']) {
            $message = sprintf('ResourceServer "%s" is registered but not enabled', $identifier);
            throw new NotRegisteredException($message, 1795527060);
        }

        // link mode needs its own instance, it talks to the provider with a different redirect URI
        $key = $linkMode ? 'linkInstance' : 'instance';
        $arguments = $entry['options']['arguments'];
        if ($linkMode) {
            $arguments['linkMode'] = true;
        }
        $entry[$key] ??= GeneralUtility::makeInstance($entry['className'], $arguments);

        return $entry[$key];
    }

    /**
     * @internal for tests
     */
    public static function reset(): void
    {
        self::$registry = [];
    }

    public static function getAvailableResourceServers(): array
    {
        $available = [];

        foreach (self::$registry as $identifier => $config) {
            if ($config['enabled']) {
                $available[] = [
                    'title' => $config['title'],
                    'identifier' => $identifier,
                    'displayName' => $config['displayName'],
                ];
            }
        }

        return $available;
    }

    /**
     * Name of a registered provider for display in the backend, also for disabled ones.
     * Unknown identifiers are shown as they are.
     */
    public static function getDisplayName(string $identifier): string
    {
        return self::$registry[$identifier]['displayName'] ?? $identifier;
    }

    /**
     * Configured "displayName", else the generic name of the implementation, else the login title.
     */
    private static function resolveDisplayName(array $options, string $className, string $title, string $identifier): string
    {
        $configured = trim((string)($options['displayName'] ?? ''));
        if ($configured !== '') {
            return $configured;
        }
        if (method_exists($className, 'getDefaultDisplayName')) {
            $generic = trim((string)$className::getDefaultDisplayName());
            if ($generic !== '') {
                return $generic;
            }
        }
        return trim($title) !== '' ? $title : $identifier;
    }

    private static function normalizeOptionsArray(array $options, string $identifier): array
    {
        $options = array_merge(
            [
                'enabled' => false,
                'arguments' => [],
            ],
            $options
        );

        $options['arguments']['providerName'] = $identifier;

        return $options;
    }
}
