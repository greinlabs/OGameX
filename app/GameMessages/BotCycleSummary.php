<?php

namespace OGame\GameMessages;

use OGame\GameMessages\Abstracts\GameMessage;

class BotCycleSummary extends GameMessage
{
    protected function initialize(): void
    {
        $this->key = 'bot_cycle_summary';
        $this->params = ['action'];
        $this->tab = 'communication';
        $this->subtab = 'information';
    }
}
