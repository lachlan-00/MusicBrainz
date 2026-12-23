<?php

require __DIR__ . '/../vendor/autoload.php';

// PHP binds sleep() at the first call, so the replacement must exist before any test calls an adapter
require __DIR__ . '/MusicBrainz/Tests/FakeSleep.php';
require __DIR__ . '/MusicBrainz/Tests/FakeTransport.php';
