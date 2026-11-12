<?php

namespace App\Services;

use App\Exceptions\BrokerUnavailableException;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Connection\AMQPStreamConnection;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

/**
 * OutboxPublisherService — wraps php-amqplib for the AGIO event bus.
 *
 * Topology:
 *   Exchange agio.events (topic, durable) — main event exchange
 *   Exchange agio.dlx    (direct, durable) — dead-letter exchange
 *   Exchange agio.retry  (topic, durable)  — delayed retry exchange
 *
 *   Queue agio.investigation  — bound to agio.events with routing key '#'
 *   Queue agio.dead_letters   — bound to agio.dlx   with routing key '#'
 *   Queue agio.retry.60s      — bound to agio.retry with routing key '#',
 *                               x-message-ttl=60000, x-dead-letter-exchange=agio.events
 *
 * Publisher confirms are used so we only mark an event published after
 * the broker has acknowledged the message.
 */
class OutboxPublisherService
{
    private ?AMQPStreamConnection $connection = null;
    private ?AMQPChannel $channel = null;
    private array $config;

    public function __construct()
    {
        $this->config = config('rabbitmq');
    }

    // ── Public API ────────────────────────────────────────────────────────────

    /**
     * Connect to RabbitMQ and declare the topology.
     * Called lazily on first publish if not already connected.
     *
     * @throws BrokerUnavailableException if connection fails
     */
    public function connect(): void
    {
        if ($this->channel !== null) {
            return; // already connected
        }

        try {
            $this->connection = new AMQPStreamConnection(
                host:            $this->config['host'],
                port:            $this->config['port'],
                user:            $this->config['user'],
                password:        $this->config['password'],
                vhost:           $this->config['vhost'],
                insist:          false,
                login_method:    'AMQPLAIN',
                login_response:  null,
                locale:          'en_US',
                connection_timeout: $this->config['connection_timeout'],
                read_write_timeout: $this->config['read_write_timeout'],
                keepalive:       false,
                heartbeat:       $this->config['heartbeat'],
            );

            $this->channel = $this->connection->channel();
            $this->channel->confirm_select(); // publisher confirms mode

            $this->declareTopology();
        } catch (\Throwable $e) {
            $this->disconnect();
            throw new BrokerUnavailableException(
                'RabbitMQ connection failed: ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * Publish a single envelope to agio.events.
     * Waits for broker ACK before returning.
     *
     * @throws BrokerUnavailableException if not connected
     * @throws \RuntimeException if the broker NACKs the message
     */
    public function publish(array $envelope): void
    {
        $this->ensureConnected();

        $nacked = false;
        $this->channel->set_nack_handler(function () use (&$nacked) {
            $nacked = true;
        });

        $routingKey = $envelope['event_type'] ?? 'unknown';

        $this->channel->basic_publish(
            msg:          $this->buildMessage($envelope),
            exchange:     $this->config['exchange'],
            routing_key:  $routingKey,
        );

        $this->channel->wait_for_pending_acks(10.0);

        if ($nacked) {
            throw new \RuntimeException("Broker NACKed message for event_type={$routingKey}");
        }
    }

    /**
     * Publish a batch of envelopes then wait for a single collective ACK.
     *
     * @param array<int, array> $envelopes
     * @throws BrokerUnavailableException if not connected
     * @throws \RuntimeException if the broker NACKs any message
     */
    public function publishBatch(array $envelopes): void
    {
        if (empty($envelopes)) {
            return;
        }

        $this->ensureConnected();

        $nacked = false;
        $this->channel->set_nack_handler(function () use (&$nacked) {
            $nacked = true;
        });

        foreach ($envelopes as $envelope) {
            $routingKey = $envelope['event_type'] ?? 'unknown';

            $this->channel->basic_publish(
                msg:         $this->buildMessage($envelope),
                exchange:    $this->config['exchange'],
                routing_key: $routingKey,
            );
        }

        $this->channel->wait_for_pending_acks(30.0);

        if ($nacked) {
            throw new \RuntimeException('Broker NACKed one or more messages in batch');
        }
    }

    /**
     * Close channel and connection if open.
     */
    public function disconnect(): void
    {
        try {
            if ($this->channel !== null) {
                $this->channel->close();
            }
        } catch (\Throwable) {
            // Ignore errors on close
        } finally {
            $this->channel = null;
        }

        try {
            if ($this->connection !== null) {
                $this->connection->close();
            }
        } catch (\Throwable) {
            // Ignore errors on close
        } finally {
            $this->connection = null;
        }
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function ensureConnected(): void
    {
        if ($this->channel === null) {
            $this->connect();
        }
    }

    /**
     * Declare all exchanges and queues.
     * Called once after the channel is opened.
     */
    private function declareTopology(): void
    {
        $cfg = $this->config;

        // ── Exchanges ─────────────────────────────────────────────────────────

        // Main event exchange
        $this->channel->exchange_declare(
            exchange:    $cfg['exchange'],   // 'agio.events'
            type:        'topic',
            passive:     false,
            durable:     true,
            auto_delete: false,
        );

        // Dead-letter exchange
        $this->channel->exchange_declare(
            exchange:    $cfg['dlx'],        // 'agio.dlx'
            type:        'direct',
            passive:     false,
            durable:     true,
            auto_delete: false,
        );

        // Retry exchange
        $this->channel->exchange_declare(
            exchange:    $cfg['retry_exchange'], // 'agio.retry'
            type:        'topic',
            passive:     false,
            durable:     true,
            auto_delete: false,
        );

        // ── Queues ────────────────────────────────────────────────────────────

        // Investigation queue — DLX on failure
        $this->channel->queue_declare(
            queue:       $cfg['queues']['investigation'],  // 'agio.investigation'
            passive:     false,
            durable:     true,
            exclusive:   false,
            auto_delete: false,
            arguments:   new AMQPTable([
                'x-dead-letter-exchange' => $cfg['dlx'],
            ]),
        );
        $this->channel->queue_bind(
            queue:       $cfg['queues']['investigation'],
            exchange:    $cfg['exchange'],
            routing_key: '#',
        );

        // Dead-letters queue
        $this->channel->queue_declare(
            queue:       $cfg['queues']['dead_letters'],  // 'agio.dead_letters'
            passive:     false,
            durable:     true,
            exclusive:   false,
            auto_delete: false,
        );
        $this->channel->queue_bind(
            queue:       $cfg['queues']['dead_letters'],
            exchange:    $cfg['dlx'],
            routing_key: '#',
        );

        // Retry queue with TTL — messages expire back to agio.events
        $this->channel->queue_declare(
            queue:       $cfg['queues']['retry_60s'],  // 'agio.retry.60s'
            passive:     false,
            durable:     true,
            exclusive:   false,
            auto_delete: false,
            arguments:   new AMQPTable([
                'x-message-ttl'          => $cfg['retry_ttl_ms'],
                'x-dead-letter-exchange' => $cfg['exchange'],
            ]),
        );
        $this->channel->queue_bind(
            queue:       $cfg['queues']['retry_60s'],
            exchange:    $cfg['retry_exchange'],
            routing_key: '#',
        );
    }

    /**
     * Build an AMQPMessage from an envelope array.
     */
    private function buildMessage(array $envelope): AMQPMessage
    {
        return new AMQPMessage(
            body:       json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            properties: [
                'delivery_mode'   => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                'content_type'    => 'application/json',
                'message_id'      => $envelope['event_id'] ?? '',
                'type'            => $envelope['event_type'] ?? '',
                'timestamp'       => time(),
            ],
        );
    }
}
