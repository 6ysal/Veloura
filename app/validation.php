<?php

function appNormalizeEmail(string $email): string
{
    return strtolower(trim($email));
}

function isValidEgyptianMobileNumber(string $phone): bool
{
    return preg_match('/\A01[0125][0-9]{8}\z/', $phone) === 1;
}
