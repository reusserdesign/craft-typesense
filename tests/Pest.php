<?php

require_once __DIR__ . '/Support/InMemoryEngine.php';

use reusser\search\tests\Support\InMemoryEngine;

function fakeEngine(): InMemoryEngine
{
    return new InMemoryEngine;
}
