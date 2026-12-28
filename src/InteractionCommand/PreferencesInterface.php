<?php
declare(strict_types=1);

namespace Crustum\AiInteraction\InteractionCommand;

use Crustum\AiInteraction\Configuration\ConfigurationStoreInterface;

/**
 * Participant preferences through the adapter.
 */
interface PreferencesInterface
{
    /**
     * Returns the participant preference store.
     *
     * @return \Crustum\AiInteraction\Configuration\ConfigurationStoreInterface Participant preference store.
     */
    public function configurationStore(): ConfigurationStoreInterface;
}
