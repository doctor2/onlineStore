<?php

namespace App\Bundle\OrderBundle\Command;

use App\Bundle\OrderBundle\Service\PaymentRecoveryService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:recover-payments',
    description: 'Восстановление зависших платежей Tinkoff через CheckOrder/GetState',
)]
class RecoverPaymentsCommand extends Command
{
    public function __construct(private PaymentRecoveryService $recoveryService)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $results = $this->recoveryService->recoverStuckPayments();

        if (count($results) === 0) {
            $io->success('Зависших платежей не найдено.');

            return Command::SUCCESS;
        }

        $io->title('Результаты восстановления платежей');

        foreach ($results as $result) {
            $io->text(sprintf(
                'Payment #%d (Tinkoff OrderId: %s): %s',
                $result['payment_id'],
                $result['tinkoff_order_id'] ?? '-',
                $result['result']
            ));
        }

        return Command::SUCCESS;
    }
}
