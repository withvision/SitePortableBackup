<?php

namespace Piwik\Plugins\SitePortableBackup\Commands;

use Piwik\Plugin\ConsoleCommand;
use Piwik\Plugins\SitePortableBackup\BackupManager;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Matomo 4 ruft execute() auf. Ab Matomo 5 ist execute() final und ruft doExecute() auf.
 * Die konkrete Klasse wird deshalb erst gewählt, wenn die Basis-Klasse bekannt ist.
 */
abstract class ExportCommandLogic extends ConsoleCommand
{
    protected function configure()
    {
        $this->setName('siteportablebackup:export');
        $this->setDescription('Exportiert die Rohdaten einer Site als JSONL oder JSONL.gz');
        $this->addOption('idsite', null, InputOption::VALUE_REQUIRED, 'ID der Site');
        $this->addOption('output', null, InputOption::VALUE_REQUIRED, 'Zieldatei, z. B. /backups/site-1.jsonl.gz');
        $this->addOption('from', null, InputOption::VALUE_REQUIRED, 'Startdatum YYYY-MM-DD in der Zeitzone der Site');
        $this->addOption('to', null, InputOption::VALUE_REQUIRED, 'Enddatum YYYY-MM-DD inklusive, Zeitzone der Site');
        $this->addOption('gzip', null, InputOption::VALUE_NONE, 'Ausgabe gzip-komprimieren');
    }

    public function perform(InputInterface $input, OutputInterface $output)
    {
        $idSite = $this->optionInt($input, 'idsite');
        $outputPath = $this->optionString($input, 'output');
        $from = $this->optionString($input, 'from');
        $to = $this->optionString($input, 'to');
        $gzip = (bool) $input->getOption('gzip');

        if ($idSite <= 0) {
            $output->writeln('<error>--idsite muss eine positive Site-ID sein.</error>');
            return 1;
        }
        if ($outputPath === '') {
            $output->writeln('<error>--output fehlt.</error>');
            return 1;
        }
        if ($gzip && substr(strtolower($outputPath), -3) !== '.gz') {
            $outputPath .= '.gz';
            $output->writeln('Dateiname ergänzt: ' . $outputPath);
        }

        $output->writeln('Exportiere Site ' . $idSite . ' nach ' . $outputPath);

        try {
            $manager = new BackupManager();
            $result = $manager->streamExport($idSite, array(
                'from' => $from,
                'to' => $to,
                'compress' => $gzip || substr(strtolower($outputPath), -3) === '.gz',
                'outputPath' => $outputPath,
                'progress' => function ($exported, $total) use ($output) {
                    $output->writeln('Besuche: ' . $exported . ' / ' . $total);
                }
            ));
        } catch (\Exception $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return 1;
        }

        $bytes = is_file($result['output']) ? filesize($result['output']) : 0;
        $output->writeln('<info>Export abgeschlossen. Besuche: ' . $result['visits'] . ', Datei: ' . $result['output'] . ' (' . $bytes . ' Bytes)</info>');
        return 0;
    }

    private function optionString(InputInterface $input, $name)
    {
        $value = $input->getOption($name);
        if ($value === null) {
            return '';
        }
        return trim((string) $value);
    }

    private function optionInt(InputInterface $input, $name)
    {
        $value = $input->getOption($name);
        if ($value === null || $value === '') {
            return 0;
        }
        return (int) $value;
    }
}

if (method_exists('Piwik\\Plugin\\ConsoleCommand', 'doExecute')) {
    class Export extends ExportCommandLogic
    {
        protected function doExecute(): int
        {
            return $this->perform($this->getInput(), $this->getOutput());
        }
    }
} else {
    class Export extends ExportCommandLogic
    {
        protected function execute(InputInterface $input, OutputInterface $output)
        {
            return $this->perform($input, $output);
        }
    }
}
