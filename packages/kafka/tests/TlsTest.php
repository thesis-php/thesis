<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Testo\Assert;
use Testo\Expect;
use Testo\Test;
use Thesis\Kafka\Config\SASLConfig;
use Thesis\Kafka\Consumer\AutoOffsetReset;
use Thesis\Kafka\Exception\AllBrokersFailed;
use Thesis\Kafka\Exception\SaslAuthenticationFailed;
use Thesis\Kafka\Producer\Record;
use Thesis\Kafka\SASL\Plain\PlainAuthenticator;
use Thesis\Kafka\Testing\Kafka;
use Thesis\Net\ClientTls;

final readonly class TlsTest
{
    private const string BROKER = 'kafka-plain-standalone:9094';
    private const string SASL_BROKER = 'kafka-plain-standalone:9095';
    private const string CERTIFICATE = '/tmp/kafka-tls/broker.pem';

    #[Test]
    public function producesAndConsumesWithTrustedCertificate(): void
    {
        Kafka
            ::connect(self::BROKER)
            ->tls(new ClientTls(caFile: self::CERTIFICATE))
            ->test(static function (Kafka $kafka): void {
                $topic = $kafka->topic();
                $kafka->producer()->produceSync(new Record(value: 'over TLS', topic: $topic));

                $consumer = $kafka->directConsumer($topic, new Consumer\Config(
                    autoOffsetReset: AutoOffsetReset::Earliest,
                ));

                Assert::same(array_column($kafka->consume($consumer, count: 1), 'value'), ['over TLS']);
            })
        ;
    }

    #[Test]
    public function rejectsUntrustedCertificate(): void
    {
        Expect::exception(AllBrokersFailed::class)->withMessageContaining('TLS handshake failed');

        Kafka::connect(self::BROKER)->tls(new ClientTls())->test(static function (): void {
            Assert::fail('The client trusted a self-signed certificate.');
        });
    }

    #[Test]
    public function rejectsTrustedCertificateForAnotherName(): void
    {
        Expect::exception(AllBrokersFailed::class)->withMessageContaining('TLS handshake failed');

        Kafka
            ::connect(self::BROKER)
            ->tls(new ClientTls(peerName: 'wrong.invalid', caFile: self::CERTIFICATE))
            ->test(static function (): void {
                Assert::fail('The client accepted a certificate for another name.');
            })
        ;
    }

    #[Test]
    public function authenticatesWithPlainOverTls(): void
    {
        Kafka
            ::connect(self::SASL_BROKER)
            ->tls(new ClientTls(caFile: self::CERTIFICATE))
            ->sasl(new SASLConfig([new PlainAuthenticator(username: 'test', password: 'test-secret')]))
            ->test(static function (Kafka $kafka): void {
                $response = $kafka->client->request(Kafka::metadataRequest());

                Assert::same(array_column($response->brokers, 'port'), [9095]);
            })
        ;
    }

    #[Test]
    public function rejectsWrongPasswordAfterTlsHandshake(): void
    {
        Expect::exception(SaslAuthenticationFailed::class);

        Kafka
            ::connect(self::SASL_BROKER)
            ->tls(new ClientTls(caFile: self::CERTIFICATE))
            ->sasl(new SASLConfig([new PlainAuthenticator(username: 'test', password: 'wrong-secret')]))
            ->test(static function (): void {
                Assert::fail('The client started with a wrong password.');
            })
        ;
    }
}
