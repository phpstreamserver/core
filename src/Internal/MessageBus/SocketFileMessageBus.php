<?php

declare(strict_types=1);

namespace PHPStreamServer\Core\Internal\MessageBus;

use Amp\ByteStream\StreamException;
use Amp\CancelledException;
use Amp\DeferredFuture;
use Amp\Future;
use Amp\Socket\ConnectException;
use Amp\Socket\DnsSocketConnector;
use Amp\Socket\Socket;
use Amp\Socket\SocketConnector;
use Amp\Socket\StaticSocketConnector;
use Amp\Socket\UnixAddress;
use Amp\TimeoutCancellation;
use PHPStreamServer\Core\MessageBus\MessageBusException;
use PHPStreamServer\Core\MessageBus\MessageInterface;
use Revolt\EventLoop;

use function Amp\async;

final class SocketFileMessageBus implements GracefulMessageBusInterface
{
    use MessageBusTrait;

    private readonly SocketConnector $connector;
    private Socket|null $socket = null;
    private Future $dispatchTail;
    private bool $stopping = false;
    private int $driverId;

    public function __construct(string $socketFile)
    {
        $this->connector = new StaticSocketConnector(new UnixAddress($socketFile), new DnsSocketConnector());
        $this->dispatchTail = Future::complete();
        $this->driverId = \spl_object_id(EventLoop::getDriver());
    }

    /**
     * @template T
     * @param MessageInterface<T> $message
     * @return Future<T>
     * @psalm-suppress PossiblyUndefinedVariable
     */
    public function dispatch(MessageInterface $message): Future
    {
        $driverId = \spl_object_id(EventLoop::getDriver());
        if ($this->driverId !== $driverId) {
            $this->driverId = $driverId;
            $this->socket?->close();
            $this->socket = null;
            $this->dispatchTail = Future::complete();
        }

        if ($this->stopping) {
            return Future::error(new ConnectException('The master message bus is stopping'));
        }

        $previousDispatch = $this->dispatchTail;
        $nextDispatch = new DeferredFuture();
        $this->dispatchTail = $nextDispatch->getFuture();

        return async(function () use ($message, $previousDispatch, $nextDispatch): mixed {
            try {
                $previousDispatch->await();
                $socket = $this->getSocket();

                $serializedMessage = \serialize($message);
                if (\strlen($serializedMessage) > self::MAX_PAYLOAD_SIZE) {
                    throw new MessageBusException('Message exceeds the maximum payload size');
                }

                $socket->write(self::encodeFrame($serializedMessage));

                $data = self::readFrame($socket, new TimeoutCancellation(self::PAYLOAD_READ_TIMEOUT, 'Message header timed out'));
                if ($data === null) {
                    throw new StreamException('Socket closed before receiving message bus response');
                }

                /** @psalm-suppress TaintedInput The response comes from the master process. */
                $response = \unserialize($data);
                \assert($response instanceof MessageBusResponse);

                if ($response->error !== null) {
                    throw new MessageBusException($response->error);
                }

                return $response->result;
            } catch (CancelledException|StreamException $e) {
                $this->socket?->close();
                $this->socket = null;
                throw $e;
            } finally {
                $nextDispatch->complete();
            }
        });
    }

    /**
     * @throws ConnectException
     */
    private function getSocket(): Socket
    {
        if ($this->socket !== null && $this->socket->isReadable() && $this->socket->isWritable()) {
            return $this->socket;
        }

        $this->socket?->close();
        $this->socket = null;

        try {
            $socket = $this->connector->connect(uri: '', cancellation: new TimeoutCancellation(self::CONNECT_TIMEOUT, 'The master message bus connection timed out'));
            $socket->write(self::HANDSHAKE);
            $handshake = self::readExactly($socket, \strlen(self::HANDSHAKE), new TimeoutCancellation(self::PROTOCOL_READ_TIMEOUT, 'Message header timed out'));

            if ($handshake !== self::HANDSHAKE) {
                throw new ConnectException('The master message bus returned an invalid protocol handshake');
            }

            return $this->socket = $socket;
        } catch (CancelledException $e) {
            throw new ConnectException(message: $e->getMessage(), previous: $e);
        }
    }

    public function stop(): Future
    {
        $this->stopping = true;
        $dispatchTail = $this->dispatchTail;
        $socket = &$this->socket;

        return async(static function () use ($dispatchTail, &$socket): void {
            $dispatchTail->await();
            $socket?->close();
            $socket = null;
        });
    }
}
