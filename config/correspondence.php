<?php

return [
    // Directed recipient exceptions, approved by management.
    // Saghar Asgari (161) and Mohammad Ali Dastamooz (152) may contact each other.
    // Active ERP access and chart visibility remain mandatory for both users.
    'recipient_exceptions' => [
        152 => [161],
        161 => [152],
    ],
];
