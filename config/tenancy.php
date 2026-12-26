<?php

return [

    /*
    | Disk that holds tenant files. Every path is confined to tenants/{ulid}/.
    | Use "s3" in production.
    */
    'disk' => env('TENANT_DISK', 'local'),

];
