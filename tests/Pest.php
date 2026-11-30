<?php

require_once __DIR__ . '/Support/InMemoryEngine.php';

use reusser\typesense\tests\Support\InMemoryEngine;

function fakeEngine(): InMemoryEngine
{
    return new InMemoryEngine;
}
