<?php

declare(strict_types=1);
/*
 * (c) NETZKOLLEKTIV GmbH <kontakt@netzkollektiv.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Netzkollektiv\EasyCredit\Api;

class Storage implements \Teambank\EasyCreditApiV3\Integration\StorageInterface
{
    protected $key = 'wc_easycredit';

    protected $session;

    protected $logger;

    public function __construct($session, $logger)
    {
        $this->session = $session;
        $this->logger = $logger;
    }

    public function set($key, $value): self
    {
        if (!$this->session) {
            return $this;
        }

        $this->logger->debug('storage::set ' . $key . ' = ' . $value);

        $data = $this->session->get($this->key);
        if (!\is_array($data)) {
            $data = [];
        }
        $data[$key] = $value;
        $this->session->set($this->key, $data);

        return $this;
    }

    public function get($key)
    {
        if (!$this->session) {
            return null;
        }
        $data = $this->session->get($this->key);
        if (isset($data[$key])) {
            $this->logger->debug('storage::get ' . $key . ' = ' . $data[$key]);
            return $data[$key];
        }
    }

    public function all(): array
    {
        if (!$this->session) {
            return [];
        }
        $data = $this->session->get($this->key);
        return \is_array($data) ? $data : [];
    }

    public function restore(array $data): self
    {
        if (!$this->session) {
            return $this;
        }

        $this->logger->info('storage::restore token = ' . ($data['token'] ?? ''));
        $this->session->set($this->key, $data);
        return $this;
    }

    public function clear(): self
    {
        if (!$this->session) {
            return $this;
        }

        $backtrace = \debug_backtrace();
        $levels = array_map(function ($level) {
            return ($level['class'] ?? '') . '::' . ($level['function'] ?? '');
        }, array_slice($backtrace, 1, 2));
        $logMessage = 'storage::clear from ' . implode(' -> ', $levels);
        $this->logger->info($logMessage);

        $this->session->set($this->key, null);
        return $this;
    }
}
