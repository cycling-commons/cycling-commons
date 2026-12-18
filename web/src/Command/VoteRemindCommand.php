<?php

// SPDX-License-Identifier: AGPL-3.0-only

declare(strict_types=1);

namespace App\Command;

use App\Vote\VoteReminder;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Emails every rider who voted in a round that closes within three days,
 * once per round. Run daily; a refused mail is tried again on the next run.
 *
 * @see docs/specs/route-domain.md §8d
 *
 * @api
 */
#[AsCommand(name: 'app:vote:remind', description: 'Email the riders who voted, three days before voting closes')]
final class VoteRemindCommand extends Command
{
    public function __construct(private readonly VoteReminder $reminder, private readonly ClockInterface $clock)
    {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $result = $this->reminder->remind($this->clock->now());
        $mailed = sprintf('%d rider(s) reminded that voting closes soon.', $result['sent']);
        if ($result['failed'] > 0) {
            $io->warning(sprintf('%s The mail server refused %d; the log names them by id, and the next run tries again.', $mailed, $result['failed']));

            return Command::FAILURE;
        }
        $io->success($mailed);

        return Command::SUCCESS;
    }
}
