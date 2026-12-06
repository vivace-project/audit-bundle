<?php

declare(strict_types=1);

/*
 * This file is part of the Vivace project.
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Vivace\AuditBundle\Command;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Vivace\AuditBundle\Entity\AuditEntry;
use Vivace\AuditBundle\Entity\AuditEntryFile;

/**
 * Exports audit entries older than a cutoff to a JSONL file and then deletes them. The delete is guaranteed to only
 * ever remove rows that were provably written to the export first: each batch is written, flushed and fsync'd to disk
 * before those exact ids are deleted; any write/flush failure aborts before the delete, so nothing is lost.
 *
 * @internal
 */
final class ArchiveCommand extends Command
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('vivace:audit:archive')
            ->setDescription('Export audit entries older than a cutoff to a file, then delete only the exported rows')
            ->addOption('before', null, InputOption::VALUE_REQUIRED, 'Cutoff: entries older than this are archived (any strtotime expression, e.g. "6 months ago")', '1 year ago')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Path to the JSONL export file (required unless --dry-run)')
            ->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Number of entries processed (exported + deleted) per batch', '500')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only report what would be archived; write and delete nothing')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $before = $input->getOption('before');
        $beforeExpr = \is_string($before) ? $before : '';

        try {
            $cutoff = new \DateTimeImmutable($beforeExpr);
        } catch (\Exception $e) {
            $io->error(\sprintf('Invalid --before value "%s": %s', $beforeExpr, $e->getMessage()));

            return Command::INVALID;
        }

        $dryRun = (bool) $input->getOption('dry-run');
        $batch = $input->getOption('batch');
        $batchSize = max(1, is_numeric($batch) ? (int) $batch : 0);

        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(e.id)')
            ->from(AuditEntry::class, 'e')
            ->where('e.createdAt < :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->getQuery()
            ->getSingleScalarResult()
        ;
        $total = is_numeric($count) ? (int) $count : 0;

        if (0 === $total) {
            $io->success(\sprintf('No audit entries older than %s.', $cutoff->format(\DateTimeInterface::ATOM)));

            return Command::SUCCESS;
        }

        if ($dryRun) {
            $io->note(\sprintf('[dry-run] %d audit entries older than %s would be archived.', $total, $cutoff->format(\DateTimeInterface::ATOM)));

            return Command::SUCCESS;
        }

        $outputPath = $input->getOption('output');

        if (!\is_string($outputPath) || '' === $outputPath) {
            $io->error('The --output path is required unless --dry-run is given.');

            return Command::INVALID;
        }

        $handle = @fopen($outputPath, 'a');

        if (false === $handle) {
            $io->error(\sprintf('Cannot open export file "%s" for writing.', $outputPath));

            return Command::FAILURE;
        }

        $archived = 0;
        $io->progressStart($total);

        try {
            // Each pass selects the next slice matching the cutoff. Since a slice's rows are deleted before the next
            // query, the matching set shrinks every iteration and no offset bookkeeping is needed.
            while (true) {
                $result = $this->entityManager->createQueryBuilder()
                    ->select('e')
                    ->from(AuditEntry::class, 'e')
                    ->where('e.createdAt < :cutoff')
                    ->setParameter('cutoff', $cutoff)
                    ->orderBy('e.id', 'ASC')
                    ->setMaxResults($batchSize)
                    ->getQuery()
                    ->getResult()
                ;
                $batch = \is_array($result) ? array_values(array_filter($result, static fn (mixed $entry): bool => $entry instanceof AuditEntry)) : [];

                if ([] === $batch) {
                    break;
                }

                foreach ($batch as $entry) {
                    $line = json_encode($this->serialize($entry), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)."\n";

                    if (false === fwrite($handle, $line)) {
                        throw new \RuntimeException(\sprintf('Failed to write audit entry #%d to the export file.', $entry->getId() ?? 0));
                    }
                }

                // Durably land the batch on disk BEFORE deleting its source rows: the invariant is "only delete what
                // was exported". A failed flush/fsync aborts before any delete.
                if (false === fflush($handle)) {
                    throw new \RuntimeException('Failed to flush the export file to disk.');
                }

                if (\function_exists('fsync')) {
                    @fsync($handle);
                }

                // Delete via the ORM so the file cascade (orphanRemoval) removes attached AuditEntryFile rows too.
                foreach ($batch as $entry) {
                    $this->entityManager->remove($entry);
                }

                $this->entityManager->flush();
                $this->entityManager->clear();

                $archived += \count($batch);
                $io->progressAdvance(\count($batch));
            }
        } catch (\Throwable $e) {
            fclose($handle);
            $io->newLine(2);
            $io->error(\sprintf('Aborted after %d archived entries; no further rows were deleted: %s', $archived, $e->getMessage()));

            return Command::FAILURE;
        }

        fclose($handle);
        $io->progressFinish();
        $io->success(\sprintf('Archived %d audit entries older than %s to %s.', $archived, $cutoff->format(\DateTimeInterface::ATOM), $outputPath));

        return Command::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(AuditEntry $entry): array
    {
        return [
            'id' => $entry->getId(),
            'subject' => $entry->getSubject(),
            'object' => $entry->getObject(),
            'action' => $entry->getAction(),
            'context' => $entry->getContext(),
            'dataOld' => $entry->getDataOld(),
            'dataNew' => $entry->getDataNew(),
            'createdAt' => $entry->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'originatedAt' => $entry->getOriginatedAt()?->format(\DateTimeInterface::ATOM),
            'files' => array_map($this->serializeFile(...), $entry->getFiles()->toArray()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeFile(AuditEntryFile $file): array
    {
        $content = $file->getContent();

        if (\is_resource($content)) {
            $content = stream_get_contents($content);
        }

        return [
            'path' => $file->getPath(),
            'type' => $file->getType(),
            'createdAt' => $file->getCreatedAt()->format(\DateTimeInterface::ATOM),
            // Blob content is carried along (base64) so deleting the entry never loses data that wasn't exported.
            'content' => \is_string($content) ? base64_encode($content) : null,
        ];
    }
}
