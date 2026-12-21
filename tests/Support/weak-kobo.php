<?php

// No strict_types here on purpose: this is how many apps call the library.
return static fn ($value) => \VinWorld\VinPay\Money::kobo($value);
