<?php

/*
|--------------------------------------------------------------------------
| AGIO Private Send
|--------------------------------------------------------------------------
| Only this file reads env(). Everything else reads config('private_send.*').
| Step 1 ships the key settings used by the encrypted cast. Step 2 completes the file.
*/

return [
    // Dedicated base64 32-byte keys (no "base64:" prefix needed, it is accepted). Never commit values.
    'data_key' => env('AGIO_PRIVATE_SEND_DATA_KEY'),
    'hash_key' => env('AGIO_PRIVATE_SEND_HASH_KEY'),
];
