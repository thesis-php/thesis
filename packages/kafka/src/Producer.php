<?php

declare(strict_types=1);

namespace Thesis\Kafka;

use Thesis\Async\Awaitable;

/**
 * A producer collects records by (topic, partition) into batches and sends each batch to the leader
 * of its partition. Create it with {@see Client::createProducer()}, wait for the records sent so far
 * with {@see Producer::flush()}, deliver the rest and release the connections with {@see Producer::close()}.
 *
 * Every call blocks its caller only. {@see Producer::produce()} returns once the records are in batches,
 * with an awaitable for the result of each record. {@see Producer::produceSync()} hands the records over
 * and waits for them.
 *
 * @api
 */
interface Producer
{
    /**
     * Hands a record, or a list of records, over to the producer and returns once each record is in a batch,
     * without waiting for the acknowledgement. The producer sends the records by its rules (the linger time,
     * a full batch, {@see Producer::flush()}, {@see Producer::close()}).
     *
     * It returns an awaitable per record, for a list in the order of $records. `await()` waits until
     * the record has a result and returns {@see Producer\Produced} when the broker has acknowledged the record.
     * It throws the error of the delivery when the record has failed, or {@see Exception\ProducerClosed}
     * when close() gave up the record. Each record of a list has its own result: some may be acknowledged
     * while others fail. `await()` can be called any number of times, in any task, and it does not flush.
     *
     * The record is sent whether or not anyone awaits it. A caller of `await()` that is cancelled, or
     * that gives up in `timeout()`, stops only its own wait. A failed record is logged at the error level
     * with its topic and partition, so an awaitable may be dropped.
     *
     * When a call fills a batch, the next calls for this partition wait until the partition takes
     * this batch to send it. The calls for other partitions and topics do not wait. A batch that
     * the linger time or {@see Producer::flush()} releases makes no call wait.
     *
     * Before a record is appended to a batch, the call can wait for the producer id, the metadata
     * of the topic and a slow partition. When the caller is cancelled during these waits, this record
     * and the records after it are not sent. The records that are already in batches are sent.
     *
     * For a single record, a failure before the record is in a batch is thrown. For a list, only
     * {@see Exception\ProducerClosed} and the cancellation of the caller are thrown. Any other failure
     * of a record, for example {@see Exception\BatchFull} in manual-flush mode, is the result of this record:
     * its `await()` throws it, and the call goes on with the next records.
     *
     * @param Producer\Record|non-empty-list<Producer\Record> $records
     * @return ($records is non-empty-list<Producer\Record> ? non-empty-list<Awaitable<Producer\Produced>> : Awaitable<Producer\Produced>)
     * @throws Exception\InvalidConfiguration if a single record has no topic and the producer has no default
     * @throws Exception\ProducerClosed if close() was called, also while this call waited
     * @throws Exception if the record could not be put into a batch, for example {@see Exception\BatchFull}
     *     in manual-flush mode; for a list, the reason is the result of the record
     */
    public function produce(Producer\Record|array $records): Awaitable|array;

    /**
     * Hands a record, or a list of records, over as {@see Producer::produce()} does, then waits until
     * each record has a result. It does not flush: the linger time and manual-flush mode apply as usual.
     * For a list, it returns the results in the order of $records.
     *
     * The records that are in batches are sent even when this call throws or its caller is cancelled.
     * To get the result of each record anyway, use {@see Producer::produce()}.
     *
     * @param Producer\Record|non-empty-list<Producer\Record> $records
     * @return ($records is non-empty-list<Producer\Record> ? non-empty-list<Producer\Produced> : Producer\Produced)
     * @throws Exception\ProducerClosed if close() was called, also while this call waited
     * @throws Exception what produce() throws for a single record, or the first error of the records,
     *     in the order of $records
     */
    public function produceSync(Producer\Record|array $records): Producer\Produced|array;

    /**
     * Sends every open batch and waits until every record that was handed over before this call
     * has a result: the records in open batches, in the queue and in flight. The errors of the records
     * are not thrown here: they are the results of {@see Producer::produce()} and {@see Producer::produceSync()}.
     *
     * The producer keeps working after this call. Use it between phases of work to make sure
     * that the earlier records have landed. To shut the producer down, use {@see Producer::close()}.
     *
     * On a closed producer this method does nothing.
     */
    public function flush(): void;

    /**
     * Closes the producer. From the moment of the call, {@see Producer::produce()} and
     * {@see Producer::produceSync()} throw {@see Exception\ProducerClosed}. The open batches are sent
     * at once, without the linger time. The method waits until every record that was handed over
     * has a result, then stops the senders and closes the connections of the producer.
     *
     * Each attempt to send a batch has a time limit, see {@see Producer\Config::$produceTimeout}.
     * With retries this wait can still be long. To limit it, call close() inside `timeout()`.
     * When the caller of close() is cancelled, the records that are not delivered yet fail with
     * {@see Exception\ProducerClosed}, the producer finishes closing, and then the cancellation propagates.
     * A batch that was already written to the socket can still reach the broker.
     *
     * The errors of the records are not thrown here: they are the results of {@see Producer::produce()}
     * and {@see Producer::produceSync()}.
     *
     * A call while another close() runs waits until the producer is closed. When the caller of
     * that call is cancelled, the records that are not delivered yet fail as described above.
     * On a closed producer this method returns at once.
     */
    public function close(): void;
}
