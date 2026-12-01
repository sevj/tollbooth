<?php

declare(strict_types=1);

namespace Tollbooth\Inbound;

use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;

/**
 * @internal
 *
 * @phpstan-import-type SourceConfig from Source
 *
 * @phpstan-type InboundConfig array{enabled: bool, connection: string, table_prefix: string, storage: ?string, local_directory: string, retention: array{content: string, receptions: string}, sources: array<string, SourceConfig>}
 */
final class InboundConfiguration
{
    public static function node(): ArrayNodeDefinition
    {
        $node = new TreeBuilder('inbound')->getRootNode();
        $node
            ->canBeEnabled()
            ->info('Everything partners send that is not a call to an API: webhooks, files, mails.')
            ->children()
                ->scalarNode('connection')
                    ->defaultValue('default')
                    ->info('Doctrine DBAL connection name or service id holding the receptions.')
                ->end()
                ->scalarNode('table_prefix')->defaultValue('tollbooth_')->end()
                ->scalarNode('storage')
                    ->defaultNull()
                    ->info('Flysystem storage (a FilesystemOperator service id) keeping the raw contents. Without it, a local folder.')
                ->end()
                ->scalarNode('local_directory')
                    ->defaultValue('%kernel.project_dir%/var/tollbooth/inbound')
                    ->info('Folder keeping the raw contents when no storage is set.')
                ->end()
                ->arrayNode('retention')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('content')->defaultValue('30 days')->info('How long raw contents are kept, for replays. Shorten it when partners send personal data.')->end()
                        ->scalarNode('receptions')->defaultValue('90 days')->info('How long the receptions themselves are listed.')->end()
                    ->end()
                ->end()
                ->arrayNode('sources')
                    ->useAttributeAsKey('name')
                    ->validate()
                        ->ifTrue(static fn (array $sources): bool => [] !== array_filter(array_keys($sources), static fn (int|string $name): bool => 1 !== preg_match('/^[a-z][a-z0-9_-]*$/', (string) $name)))
                        ->thenInvalid('Inbound source names are lower-case slugs ([a-z][a-z0-9_-]*): %s')
                    ->end()
                    ->arrayPrototype()
                        ->validate()
                            ->ifTrue(static fn (array $source): bool => 'webhook' === $source['channel'] && null === $source['path'])
                            ->thenInvalid('A webhook source needs a path: %s')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $source): bool => 'files' === $source['channel'] && null === $source['storage'])
                            ->thenInvalid('A files source needs a storage (a Flysystem FilesystemOperator service id): %s')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $source): bool => 'mailbox' === $source['channel'] && !\is_string(\is_array($source['mailbox'] ?? null) ? ($source['mailbox']['dsn'] ?? null) : null))
                            ->thenInvalid('A mailbox source needs mailbox.dsn: imaps://user:password@host:993. %s')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $source): bool => 'flag' === self::after($source, 'action') && 'mailbox' !== $source['channel'])
                            ->thenInvalid('"after: flag" is for mailboxes only: %s')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $source): bool => \is_string($source['subject'] ?? null) && false === @preg_match($source['subject'], ''))
                            ->thenInvalid('The subject filter is not a valid regular expression: %s')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $source): bool => 'move' === self::after($source, 'action') && null === self::after($source, 'move_to'))
                            ->thenInvalid('"after: move" needs a move_to folder: %s')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $source): bool => null === $source['handler'] && null === $source['workflow'] && true !== self::outcomes($source, 'enabled') && true !== ($source['pull'] ?? false))
                            ->thenInvalid('An inbound source needs a handler (a service implementing Tollbooth\Inbound\InboundHandlerInterface), a workflow, outcomes, or pull: true: %s')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $source): bool => true === ($source['pull'] ?? false) && (null !== $source['handler'] || null !== $source['workflow']))
                            ->thenInvalid('A pull source is read in batches by a workflow step: it has no handler and no workflow of its own: %s')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $source): bool => \is_string($reference = self::outcomes($source, 'reference')) && !str_starts_with($reference, 'json:') && false === @preg_match($reference, ''))
                            ->thenInvalid('outcomes.reference is a regular expression on the file name ("/^ack-(?<reference>.+)$/") or a JSON path ("json:data.message_id"): %s')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $source): bool => 'webhook' === $source['channel'] && null === ($source['event_id'] ?? null) && 'external_id' === self::deduplicate($source, 'by'))
                            ->thenInvalid('A webhook source deduplicated by external_id needs an event_id: without one, no reception would ever be a duplicate (use by: none to say so).')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $source): bool => !self::isDuration(self::deduplicate($source, 'within'), true) || !self::isDuration($source['max_hold'] ?? null, false))
                            ->thenInvalid('deduplicate.within and max_hold are durations such as "10 minutes" or "1 hour".')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $source): bool => 'hmac' === self::verify($source, 'type') && (null === self::verify($source, 'header') || null === self::verify($source, 'secret')))
                            ->thenInvalid('An hmac verification needs a header and a secret: %s')
                        ->end()
                        ->validate()
                            ->ifTrue(static fn (array $source): bool => 'provider' === self::verify($source, 'type') && null === self::verify($source, 'service'))
                            ->thenInvalid('A provider verification needs a service implementing Tollbooth\Inbound\Webhook\InboundVerifierInterface: %s')
                        ->end()
                        ->children()
                            ->enumNode('channel')->values(['webhook', 'files', 'mailbox'])->isRequired()->end()
                            ->scalarNode('partner')
                                ->defaultNull()
                                ->info('The partner key, the same in every Switchyard product. Defaults to the source name.')
                                ->validate()->ifTrue(static fn (mixed $key): bool => \is_string($key) && 1 !== preg_match('/^[a-z][a-z0-9_-]*$/', $key))->thenInvalid('Partner keys are lower-case slugs ([a-z][a-z0-9_-]*): %s')->end()
                            ->end()
                            ->scalarNode('path')->defaultNull()->info('Webhook path, outside the API groups (/hooks/stripe), or the folder a files source reads (/out).')->end()
                            ->scalarNode('storage')->defaultNull()->info('Files: the Flysystem storage (FilesystemOperator service id) holding the partner\'s files: an SFTP server, a bucket, a local folder.')->end()
                            ->scalarNode('pattern')->defaultValue('*')->info('Files: shell pattern on the file name: "orders_*.csv".')->end()
                            ->booleanNode('recursive')->defaultFalse()->end()
                            ->scalarNode('stable_for')->defaultValue('60 seconds')->info('Files: skip files changed more recently, still being written.')->end()
                            ->arrayNode('after')
                                ->addDefaultsIfNotSet()
                                ->beforeNormalization()->ifString()->then(static fn (string $action): array => ['action' => $action])->end()
                                ->beforeNormalization()->ifTrue(static fn (mixed $after): bool => \is_array($after) && isset($after['move_to']) && !isset($after['action']))->then(static fn (array $after): array => ['action' => 'move'] + $after)->end()
                                ->children()
                                    ->enumNode('action')->values(['move', 'delete', 'leave', 'flag'])->defaultValue('leave')->info('What to do with a file or mail once kept: move it, delete it, flag it as seen (mailboxes), or leave it (then known by its path, size and date, or its Message-ID).')->end()
                                    ->scalarNode('move_to')->defaultNull()->end()
                                ->end()
                            ->end()
                            ->arrayNode('mailbox')
                                ->addDefaultsIfNotSet()
                                ->beforeNormalization()->ifString()->then(static fn (string $dsn): array => ['dsn' => $dsn])->end()
                                ->children()
                                    ->scalarNode('dsn')->defaultNull()->info('Mailboxes: imaps://user:password@host:993 (put it in an environment variable).')->end()
                                    ->scalarNode('folder')->defaultValue('INBOX')->end()
                                ->end()
                            ->end()
                            ->arrayNode('from')
                                ->info('Mailboxes: accepted senders, shell patterns on the address: ["*@supplier.example"]. Anyone when empty; it is a weak check, the sender can be forged.')
                                ->beforeNormalization()->castToArray()->end()
                                ->scalarPrototype()->end()
                            ->end()
                            ->scalarNode('subject')->defaultNull()->info('Mailboxes: a regular expression the subject must match: "/price list/i".')->end()
                            ->scalarNode('attachments')->defaultNull()->info('Mailboxes: each attachment matching this shell pattern ("*.csv") becomes a reception; without it, each whole mail does.')->end()
                            ->arrayNode('expect')
                                ->info('When something must have arrived, or the source is late: { every: 6 hours } or { schedule: "0 8 * * 1-5", grace: 30 minutes }.')
                                ->addDefaultsIfNotSet()
                                ->validate()
                                    ->ifTrue(static fn (array $expect): bool => null !== $expect['every'] && null !== $expect['schedule'])
                                    ->thenInvalid('An expectation is either "every" or "schedule", not both: %s')
                                ->end()
                                ->children()
                                    ->scalarNode('every')->defaultNull()->info('At least one reception in every such period: "6 hours".')->end()
                                    ->scalarNode('schedule')->defaultNull()->info('A cron expression: one reception is due by each of its times ("0 8 * * 1-5": by 8:00 on weekdays). Needs dragonmantank/cron-expression.')->end()
                                    ->scalarNode('grace')->defaultValue('30 minutes')->info('Late first, then missing once this has passed too.')->end()
                                    ->scalarNode('timezone')->defaultValue('UTC')->end()
                                ->end()
                            ->end()
                            ->scalarNode('credentials_expire_at')->defaultNull()->info('When the access the partner gave us expires (an SSH key, a password, an access key): "2027-03-31". Health warns 30 days before.')->end()
                            ->scalarNode('poll_every')->defaultValue('5 minutes')->info('Files and mailboxes: how often Headway runs tollbooth:inbound:poll for this source.')->end()
                            ->arrayNode('verify')
                                ->addDefaultsIfNotSet()
                                ->beforeNormalization()->ifString()->then(static fn (string $type): array => ['type' => $type])->end()
                                ->children()
                                    ->enumNode('type')->values(['none', 'hmac', 'provider'])->defaultValue('none')->end()
                                    ->scalarNode('header')->defaultNull()->end()
                                    ->scalarNode('secret')->defaultNull()->end()
                                    ->enumNode('algorithm')->values(['sha256', 'sha512', 'sha1'])->defaultValue('sha256')->end()
                                    ->enumNode('encoding')->values(['hex', 'base64'])->defaultValue('hex')->end()
                                    ->scalarNode('prefix')->defaultValue('')->info('Text before the signature in the header: "sha256=".')->end()
                                    ->enumNode('scheme')->values(['plain', 'timestamped'])->defaultValue('plain')->info('timestamped: a "t=…,v1=…" header signing "timestamp.body", as Stripe does.')->end()
                                    ->integerNode('tolerance')->defaultValue(300)->min(1)->end()
                                    ->scalarNode('service')->defaultNull()->end()
                                    ->arrayNode('allowed_ips')->scalarPrototype()->end()->end()
                                ->end()
                            ->end()
                            ->scalarNode('event_id')->defaultNull()->info('Where the partner\'s event id is, for deduplication: a JSON path ("data.id") or "header:X-Event-Id".')->end()
                            ->integerNode('max_body_size')->defaultValue(1048576)->min(1)->end()
                            ->scalarNode('handler')->defaultNull()->info('Service implementing Tollbooth\Inbound\InboundHandlerInterface.')->end()
                            ->scalarNode('workflow')->defaultNull()->info('Fluxx workflow started for each reception, with the reception as its cause.')->end()
                            ->arrayNode('deduplicate')
                                ->info('Which earlier receptions make a new one a duplicate (kept, not handled). by: either (same external id or same content, the default), external_id, content, or none; within: compare only with the receptions of that last period ("10 minutes"), the whole retention when empty.')
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->enumNode('by')->values(['either', 'external_id', 'content', 'none'])->defaultValue('either')->end()
                                    ->scalarNode('within')->defaultNull()->end()
                                ->end()
                            ->end()
                            ->enumNode('contents')->values(['filesystem', 'database'])->defaultValue('filesystem')->info('Where this source keeps the raw contents it receives: filesystem (inbound.storage, a local folder by default) or database (a table next to the receptions, for small payloads such as webhooks; a content is read whole).')->end()
                            ->scalarNode('max_hold')->defaultValue('1 hour')->info('How long a reception whose handling said "try again later" (switchyard-contracts\' RetryLaterFailure, such as a Fluxx run already running on the same object) may stay held before it fails.')->end()
                            ->booleanNode('pull')->defaultFalse()->info('The receptions wait to be read in batches by a workflow step (the reception feed of switchyard-contracts ^1.4) instead of being handled one by one.')->end()
                            ->arrayNode('outcomes')
                                ->info('Receptions answering a send of ours (an ack file next to the file we dropped, a delivery report): each one dispatches switchyard-contracts\' DeferredOutcome events, which Signalbox attaches to the send.')
                                ->canBeEnabled()
                                ->children()
                                    ->enumNode('kind')->values(['file', 'message', 'call', null])->defaultNull()->info('Which kind of send they answer: file (the reference is the dropped file\'s basename), message (a Message-ID without angle brackets) or call (a job id). "file" for files sources when unset.')->end()
                                    ->scalarNode('reference')->defaultNull()->info('Where the send\'s reference is: a regular expression on the file or attachment name, its "reference" group or else its first one ("/^ack-(?<reference>.+)$/"), or a JSON path in the body ("json:data.message_id"). Without it, a reader gives each outcome its own.')->end()
                                    ->enumNode('status')->values(['succeeded', 'failed', 'progress'])->defaultValue('succeeded')->info('Without a reader: the whole reception is one outcome with this status.')->end()
                                    ->scalarNode('reader')->defaultNull()->info('Service implementing Tollbooth\Inbound\Outcome\OutcomeReaderInterface, reading the outcomes in the content: one per line of an ack file.')->end()
                                ->end()
                            ->end()
                            ->arrayNode('retention')
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->scalarNode('content')->defaultNull()->end()
                                    ->scalarNode('receptions')->defaultNull()->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $node;
    }

    /**
     * @param array<mixed> $source
     */
    private static function deduplicate(array $source, string $key): ?string
    {
        $deduplicate = $source['deduplicate'] ?? null;
        $value = \is_array($deduplicate) ? ($deduplicate[$key] ?? null) : null;

        return \is_string($value) ? $value : null;
    }

    private static function isDuration(mixed $value, bool $nullable): bool
    {
        if (null === $value) {
            return $nullable;
        }
        if (!\is_string($value)) {
            return false;
        }
        try {
            return Duration::seconds($value) > 0;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * @param array<mixed> $source
     */
    private static function verify(array $source, string $key): mixed
    {
        return \is_array($source['verify'] ?? null) ? ($source['verify'][$key] ?? null) : null;
    }

    /**
     * @param array<mixed> $source
     */
    private static function outcomes(array $source, string $key): mixed
    {
        return \is_array($source['outcomes'] ?? null) ? ($source['outcomes'][$key] ?? null) : null;
    }

    /**
     * @param array<mixed> $source
     */
    private static function after(array $source, string $key): mixed
    {
        return \is_array($source['after'] ?? null) ? ($source['after'][$key] ?? null) : null;
    }
}
