<?php
declare(strict_types=1);

/*
 * 	This File is part of Toteph42 FilesyncBundle
 *
 *	@copyright	(c) Florian Daeumling, Germany. All right reserved
 * 	@license 	https://www.gnu.org/licenses/gpl-3.0.en.html
 */

namespace Toteph42\FilesyncBundle\Command;

use Contao\CoreBundle\Filesystem\Dbafs\ChangeSet\ChangeSet;
use Contao\CoreBundle\Filesystem\Dbafs\DbafsManager;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Model\Collection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatterStyle;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Contao\FilesModel;
use Contao\MemberGroupModel;
use Contao\MemberModel;
use Contao\FormModel;
use Contao\FormFieldModel;
use function Safe\array_flip;

#[AsCommand(
    name: 'toteph42:filesync',
    description: 'Synchronizes the registered DBAFS with the virtual filesystem and notify users.',
)]
class FilesyncCommand extends Command
{
	public const _dbg = 0; // 0-normal;1-debug

    public function __construct(
    		private readonly DbafsManager $dbafsManager,
    		private readonly ContaoFramework $framework,
    		private readonly MailerInterface $mailer)
    {
    	parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
		$output->writeln('Synchronizing…');

        $time = microtime(true);
        $changeSet = $this->dbafsManager->sync(...$input->getArgument('paths'));
        $timeTotal = round(microtime(true) - $time, 2);

        // send notification
        $this->notify($changeSet, $output);

        $this->renderStats($changeSet, $output);

        (new SymfonyStyle($input, $output))->success("Synchronization complete in {$timeTotal}s.");

        return Command::SUCCESS;
    }

    protected function configure(): void
    {
        $this->addArgument('paths', InputArgument::IS_ARRAY, 'Optional path(s) for partial synchronization.');
    }

    private function renderStats(ChangeSet $changeSet, OutputInterface $output): void
    {
    	if ($changeSet->isEmpty())
        {
            $output->writeln('No changes.');
            return;
        }

     	$table = new Table($output);
        $table->setHeaders(['Action', 'Resource / Change']);

        $output->getFormatter()->setStyle('hash', new OutputFormatterStyle('yellow'));
        $output->getFormatter()->setStyle('newpath', new OutputFormatterStyle('green'));
        $output->getFormatter()->setStyle('oldpath', new OutputFormatterStyle('red'));

        foreach ($changeSet->getItemsToCreate() as $itemToCreate) {
            $table->addRow([
                'add',
                "<newpath>{$itemToCreate->getPath()}</newpath> (new hash: <hash>{$itemToCreate->getHash()}</hash>)",
            ]);
        }

        foreach ($changeSet->getItemsToUpdate() as $itemToUpdate) {
            if ($itemToUpdate->updatesPath()) {
                $change = "{$itemToUpdate->getExistingPath()} → <newpath>{$itemToUpdate->getNewPath()}</newpath>";
                $action = 'move';
            } else {
                $change = $itemToUpdate->getExistingPath();
                $action = 'update';
            }

            if ($itemToUpdate->updatesHash()) {
                $change .= " (updated hash: <hash>{$itemToUpdate->getNewHash()}</hash>)";
            }

            $table->addRow([$action, $change]);
        }

        foreach ($changeSet->getItemsToDelete() as $itemToDelete) {
            $table->addRow(['delete', "<oldpath>{$itemToDelete->getPath()}</oldpath>"]);
        }

        $table->render();

        $output->writeln(
            \sprintf(
                ' Total items added: %s | updated/moved: %s | deleted: %s',
                \count($changeSet->getItemsToCreate()),
                \count($changeSet->getItemsToUpdate()),
                \count($changeSet->getItemsToDelete()),
            ),
        );
    }

    private function notify(ChangeSet $changeSet, OutputInterface $output): void
    {

		$output->writeln('Checking for file notification…');

    	// initialize framework
        $this->framework->initialize();

        // get all changes
	   	$all_files = [];

    	// get list of all files
    	foreach (array_merge($changeSet->getItemsToCreate(), $changeSet->getItemsToUpdate()) as $item)
			$all_files[] = substr(strpos(get_class($item), 'ItemToCreate') ? $item->getPath() : $item->getExistingPath(), 6);

		sort($all_files);

       	// sort out user files
        $ufiles = [];
        $home_files = [];
        $forms  = [];
	   	$users  = MemberModel::findAll();

	   	foreach ($users as $usr)
	   	{
	   		$msg = '+++ User "'.$usr->firstname.' '.$usr->lastname.'" ';

	   		// disabled?
	   		if ($usr->disable)
	   		{
   				if (self::_dbg)
    				$output->writeln($msg.'disabled - skipping');
	   			continue;
	   		}

	   		// file synchronization disabled
			if (!$usr->filesync)
			{
 	 			if (self::_dbg)
 					$output->writeln($msg.'excluded from notification - skipping');
				continue;
			}

	   		// home directory set?
			if ($usr->homeDir && ($obj = FilesModel::findByUuid($usr->homeDir)))
			{
				foreach ($all_files as $k => $file)
				{
					$path = substr($obj->path, 6);
					if (str_starts_with($file, $path.'/'))
					{
				   		if (!isset($ufiles[$usr->id]))
				   			$ufiles[$usr->id] = [];

						$ufiles[$usr->id][] = $file;
						$home_files[$k] = true;
					}
				}
			} elseif (self::_dbg)
			{
				$output->writeln($msg.'has no home directory - skipping');
				continue;
			}
	   	}

	   	$all_files = array_diff_key($all_files, $home_files);

	   	// sort out group files
	   	$gfiles = [];
    	foreach (MemberGroupModel::findAll() as $item)
    	{
			$name = substr($item->name, 0, 4) == 'WEG ' ? substr($item->name, 4) : $item->name;
  			foreach ($all_files as $k => $file)
			{
				if (str_starts_with($file, $name.'/'))
				{
					$gfiles[$item->id][] = substr($file, strlen($name) + 1);
					unset($all_files[$k]);
				}
			}

 			// try to find form for group
    		if (!($form = FormModel::findByTitle($item->name)) || $form->format != 'email')
    		{
    			if (self::_dbg)
    				$output->writeln('+++ No E-Mail form found for group "'.$item->name.'" - skipping');
   				continue;
    		}
    		$forms[$item->id] = $form;
	   	}

		// notify user
	   	foreach ($users as $usr)
	   	{
	   		$msg = 'Checking "'.$usr->firstname.' '.$usr->lastname.'"';

			//  no groups, no mail
			if (is_null($usr->groups))
				continue;

			if ($usr->disable || !$usr->filesync)
				continue;

			$files = isset($ufiles[$usr->id]) ? $ufiles[$usr->id] : [];

			// groups with changed files and an e-mail form
			$groups = unserialize($usr->groups) ?: [];
			$notify = array_filter($groups, static fn ($grp) => isset($gfiles[$grp], $forms[$grp]));

			// only the home directory changed: use the first e-mail form of the user's groups
			if (!$notify && $files)
				$notify = array_slice(array_filter($groups, static fn ($grp) => isset($forms[$grp])), 0, 1);

			foreach ($notify as $grp)
			{
			    // crea<te email
			   	$email = new Email();
			   	$email->subject($forms[$grp]->subject);
		   		$email->from($forms[$grp]->recipient);

		   		$txt = '';
				foreach (FormFieldModel::findByPId($forms[$grp]->id) as $field)
				{
					if ($field->type == 'explanation')
						$txt = $field->text;
				}

				// build a fresh list for every group
				$list = array_merge($files, $gfiles[$grp] ?? []);

				$email->html(str_replace('[[files]]', implode('<br>', $list), $txt));
				$name = $usr->firstname.' '.$usr->lastname.' <'.$usr->email.'>';

				$email->to($name);
				if (!self::_dbg)
					$this->mailer->send($email);
				else
					foreach ($list as $file)
						$output->writeln('Changed file for user "'.$name.'": '.$file);
			}
		}
    }

}
