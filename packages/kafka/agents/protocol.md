# Kafka wire format

## Compression

- The development and CI image includes zlib, snappy, lz4 and zstd. They stay optional at runtime.
  To check Java compatibility, set a topic's `compression.type` to a different codec from the producer's.
  Kafka must decode the batch and write it again. A round trip alone can hide a framing error.
- Write raw Snappy and read both raw and xerial blocks. Use LZ4 frame functions. The block functions
  failed in both directions against Kafka 3.9. Only LZ4 can need the full output before checking the limit,
  when the frame omits its content size.
- Bound Zstd input by block, since a small input chunk can contain many run-length blocks.
  A block produces at most 128 KiB. Check the Snappy limit across all blocks in the batch.

## Protocol

- Keep the frame length in the response buffer. A full-range substring shares its storage with the input.
  The correlation ID starts at byte 4 and the response body of ApiVersions at byte 8, also on fallback.
- Read the CRC payload once and decode from that bounded buffer. A malformed record must never consume
  bytes of the next batch. Keep record batch encoding and decoding linear (`make bench P=kafka`).
- Validate each offset delta against the batch bounds. The fetcher skips filtering when the batch starts
  at or after the requested position, so it relies on no record preceding the first offset.
- Omit known tags at their schema defaults. A nested struct with unknown tags still needs encoding.
  Check tag collisions even when the known value will be omitted.
- For `LogAppendTime`, use the batch's `maxTimestamp` for every record. The broker leaves the producer's
  timestamp deltas in place. Only `CreateTime` uses them.
- `Protocol\Errors::for()` keeps top-level errors alongside nested errors. Give responses a dedicated
  mapper when callers need structured context such as a topic and partition. The fallback scans generated
  fields for error codes and messages.

- To update the Apache Kafka schemas in `codegen/schemas/messages/`, run `make kafka-sync-schemas` for the
  latest stable release or `make kafka-sync-schemas KAFKA_VERSION=4.2.0` for a specific tag. The download
  leaves files absent from the release in place. Check for removed schemas before regenerating. Never edit
  the schemas by hand.
- Files in `src/Protocol/Generated/` are never edited by hand. After changing `codegen/` or updating the schemas,
  run `make kafka-generate`. It writes every file and deletes those no longer generated.
  The output passes PHP CS Fixer and Rector as it is, so a change of the generator is checked
  with `make fix P=kafka/src/Protocol/Generated`, which must change nothing. `codegen/Generator/Ast/Printer.php`
  puts the blank lines of the fixer and wraps a call with named arguments (`Ast::named()`) where a line would pass
  120 characters. A `@param` is written as `phpdoc_annotation_without_dot` leaves it. A field named like a variable
  of `decode()` is read into `$<name>Field`: `Version` of `LeaderChangeMessage` overwrote `$version`, the version
  passed to its structs. `tests/Generator/GeneratorTest.php` tests the generator, and `generatedCodeIsUpToDate()`
  fails on a stale or extra file. Commit the generator change and the generated files together.
- Kafka error codes are mapped through `Protocol\ErrorCode` and the enums of `Protocol\Error\`.
  A raw number is compared only with `0` (no error).
- Whatever a broker sends, a decoding failure is a `Thesis\Kafka\Exception` (`MalformedResponse`): any other
  exception would escape the reader and fail the client's group.

## Codec decisions

- `Protocol\Reader` and `Protocol\Writer` stay a codec of their own over a string instead of `Io\Buffer`:
  Kafka needs a rewind (`Reader::reset()`, an ApiVersions body decoded twice), compact and nullable forms
  with their own errors, and about 500 generated classes call them.
- The generator keeps `null` for a nullable field that a version does not have. The Java client gives `""`,
  an empty array or an empty struct there.
- `ramsey/uuid` stays for topic ids: the user decided to keep `UuidInterface` in the API.
