<?php
namespace verbb\zen\queue\jobs;

use verbb\zen\Zen;
use verbb\zen\models\Settings;

use Craft;
use craft\db\Table;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\queue\BaseJob;

use Exception;
use Throwable;

class RunImport extends BaseJob
{
    // Properties
    // =========================================================================

    public string $taskId = '';
    public string $filename = '';
    public array $elementsToExclude = [];
    public bool $allowUserPrivileges = false;


    // Public Methods
    // =========================================================================

    public function execute($queue): void
    {
        $filename = $this->filename;
        $elementsToExclude = $this->elementsToExclude;

        /* @var Settings $settings */
        $settings = Zen::$plugin->getSettings();

        $importService = Zen::$plugin->getImport();
        $importService->setAllowUserPrivileges($this->allowUserPrivileges);

        $elementsToImport = $importService->getElementsToImport($filename, $elementsToExclude);

        $total = count($elementsToImport);

        // Reset any logged for this task, just in case
        Zen::resetProcessingLog($this->taskId);

        foreach ($elementsToImport as $i => $elementImportAction) {
            // Catch errors so we can first log them for output, then throw as normal
            try {
                $step = ($i + 1);

                // Store finished text rather than using `Translation::prep()`. Craft would translate that each time it lists the
                // queue, which throws an error on every control panel page while Zen is disabled.
                $this->setProgress($queue, $step / $total, Craft::t('zen', 'Importing element {step, number} of {total, number}', [
                    'step' => $step,
                    'total' => $total,
                ]));

                $success = $importService->runElementAction($elementImportAction);

                if (!$success) {
                    $code = 0;
                    $errorMessage = Craft::t('zen', 'An unknown error occurred.');

                    if ($elementImportAction->element->getErrors()) {
                        // No need to show the trace info when there are element errors
                        $code = 1;
                        $errorMessage = Json::encode($elementImportAction->element->getErrors());
                    }

                    // Stop any further processing
                    throw new Exception($errorMessage, $code);
                } else {
                    Zen::addProcessingLog($this->taskId, [
                        'success' => true,
                        'element' => [
                            'type' => $elementImportAction->elementType::displayName(),
                            'label' => Html::encode(Zen::getLogLabel($elementImportAction->element)),
                            'uid' => $elementImportAction->element->uid,
                        ],
                    ]);
                }
            } catch (Throwable $e) {
                // Store process log as a cache, a local property won't work
                Zen::addProcessingLog($this->taskId, [
                    'success' => false,
                    'error' => Html::encode($e->getMessage()),
                    'trace' => $e->getCode() !== 1 ? Html::encode($e->getTraceAsString()) : null,
                    'element' => [
                        'type' => $elementImportAction->elementType::displayName(),
                        'label' => Html::encode(Zen::getLogLabel($elementImportAction->element)),
                        'uid' => $elementImportAction->element->uid,
                    ],
                ]);

                if ($settings->stopOnError) {
                    throw $e;
                }
            }
        }

        $this->setProgress($queue, 0.99, Craft::t('zen', 'Running post-import tasks.'));

        $importService->runPostImport();

        $this->setProgress($queue, 1, Craft::t('zen', 'Successfully imported.'));
    }

    // Protected Methods
    // =========================================================================

    protected function defaultDescription(): ?string
    {
        // Craft also asks for this just before running the job, where an error would stop the rest of the queue. Zen’s
        // translations aren’t available while it’s disabled.
        if (!Zen::$plugin) {
            return 'Importing content via Zen.';
        }

        return Craft::t('zen', 'Importing content via Zen.');
    }
}
