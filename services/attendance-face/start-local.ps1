$ErrorActionPreference = 'Stop'
$project = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$envFile = Join-Path $project '.env'
$keyLine = Get-Content $envFile | Where-Object { $_ -match '^ATTENDANCE_FACE_KEY=' } | Select-Object -Last 1
if (!$keyLine) { throw 'ATTENDANCE_FACE_KEY must be configured privately in .env' }
$env:ATTENDANCE_FACE_KEY = $keyLine.Substring('ATTENDANCE_FACE_KEY='.Length).Trim('"',"'")
$env:DEEPFACE_HOME = Join-Path $project 'storage/app/private/attendance-face-models'
$env:TF_USE_LEGACY_KERAS = '1'
$env:PYTHONUTF8 = '1'
$env:PYTHONIOENCODING = 'utf-8'
Set-Location $PSScriptRoot
& (Join-Path $project 'storage/app/private/attendance-face-runtime/Scripts/python.exe') -m uvicorn server:app --host 127.0.0.1 --port 8012 --no-access-log
