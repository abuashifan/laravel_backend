<?php

use App\Shared\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [HealthController::class, 'index']);

require base_path('app/Modules/Auth/Routes/api.php');
require base_path('app/Modules/Admin/Routes/api.php');
require base_path('app/Modules/Companies/Routes/api.php');
require base_path('app/Modules/Setup/Routes/api.php');
require base_path('app/Modules/Settings/Routes/api.php');
require base_path('app/Modules/Access/Routes/api.php');
require base_path('app/Modules/Dashboard/Routes/api.php');
require base_path('app/Modules/Accounting/Routes/api.php');
require base_path('app/Modules/OpeningBalance/Routes/api.php');
require base_path('app/Modules/Imports/Routes/api.php');
require base_path('app/Modules/MasterData/Routes/api.php');
require base_path('app/Modules/Journal/Routes/api.php');
require base_path('app/Modules/Reports/Routes/api.php');
require base_path('app/Modules/Sales/Routes/api.php');
require base_path('app/Modules/Purchase/Routes/api.php');
require base_path('app/Modules/CashBank/Routes/api.php');
require base_path('app/Modules/Inventory/Routes/api.php');
require base_path('app/Modules/FixedAssets/Routes/api.php');
require base_path('app/Modules/Budget/Routes/api.php');
require base_path('app/Modules/Tax/Routes/api.php');
require base_path('app/Modules/Pos/Routes/api.php');
require base_path('app/Modules/Gudang/Routes/api.php');
require base_path('app/Modules/Workspace/Routes/api.php');
