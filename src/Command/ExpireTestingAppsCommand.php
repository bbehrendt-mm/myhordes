<?php


namespace App\Command;

use App\Entity\ExternalApp;
use App\Service\Actions\Mercure\BroadcastViaMercureAction;
use App\Service\CrowService;
use Doctrine\Common\Collections\Criteria;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Zenstruck\ScheduleBundle\Attribute\AsScheduledTask;

#[AsCommand(
    name: 'app:external-apps:expire',
    description: 'Disables external apps that have been in testing mode for too long and revokes their API keys.'
)]
#[AsScheduledTask('21 0 * * *', description: 'Disable external apps with an expired testing period and revoke their API keys.')]
class ExpireTestingAppsCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CrowService $crow,
        private readonly BroadcastViaMercureAction $broadcast,
    )
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list the affected apps without changing them.')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Disabled apps that still have a key are included on purpose, since the API accepts their keys as well.
        // Apps that are disabled and have no key have been processed already.
        $apps = $this->entityManager->getRepository(ExternalApp::class)->matching(
            Criteria::create(true)
                ->where( Criteria::expr()->eq( 'testing', true ) )
                ->andWhere( Criteria::expr()->orX(
                    Criteria::expr()->eq( 'active', true ),
                    Criteria::expr()->isNotNull( 'secret' ),
                ) )
        )->filter( fn(ExternalApp $app) => $app->isTestingExpired() );

        if ($apps->isEmpty()) {
            $output->writeln('No external apps with an expired testing period.');
            return Command::SUCCESS;
        }

        $table = new Table($output)->setHeaders(['ID', 'Name', 'Owner', 'Testing since', 'Expired at']);
        foreach ($apps as $app)
            $table->addRow([
                $app->getId(),
                $app->getName(),
                $app->getOwner()?->getUsername() ?? '--',
                $app->getTestingSince()->format('Y-m-d H:i:s'),
                $app->getTestingExpiration()->format('Y-m-d H:i:s'),
            ]);
        $table->render();

        if ($input->getOption('dry-run')) return Command::SUCCESS;

        foreach ($apps as $app) {
            $this->entityManager->persist( $app->setSecret( null )->setActive( false ) );
            if ($app->getOwner())
                $this->entityManager->persist( $this->crow->createPM_appTestingExpired( $app->getOwner(), $app->getName() ) );
        }
        $this->entityManager->flush();

        // Remove the apps from the header of owners who are currently online
        foreach ($apps as $app)
            if ($app->getOwner())
                ($this->broadcast)( 'external-app-delete', [ 'app' => $app->getId() ], users: $app->getOwner() );

        $output->writeln("Disabled <info>{$apps->count()}</info> external apps.");

        return Command::SUCCESS;
    }
}
