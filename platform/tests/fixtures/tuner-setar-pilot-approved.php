<?php
/**
 * TEST-ONLY approved-shape wrapper fixture. It mimics the server-only
 * platform/content/tuner/setar-approved.php production wrapper and is
 * excluded from deployment packaging. The underlying data is synthetic.
 */
return json_decode( (string) file_get_contents( __DIR__ . '/tuner-setar-pilot-draft.json' ), true, 512, JSON_THROW_ON_ERROR );
