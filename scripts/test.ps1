# SPDX-License-Identifier: GPL-3.0-only

param([string] $DockerContext = '')
$ErrorActionPreference = 'Stop'
$repo = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
# Run the PHP checks on the exact base image the upload service ships with.
$phpImage = ((Get-Content -LiteralPath (Join-Path $repo 'upload-service/php/Dockerfile') -TotalCount 1) -replace '^FROM\s+', '').Trim()
$phpStyleImage = 'ghcr.io/php-cs-fixer/php-cs-fixer:3-php8.4'
$dockerArgs = @()
if ($DockerContext) { $dockerArgs += @('--context', $DockerContext) }
function Check([string] $Program, [string[]] $Arguments) {
    & $Program @Arguments
    if ($LASTEXITCODE -ne 0) { throw "$Program failed ($LASTEXITCODE)." }
}
function Php([string] $Script) {
    Check 'docker' ($dockerArgs + @('run','--rm','-v',"${repo}:/workspace:ro",'-w','/workspace','--entrypoint','php',$script:phpImage,$Script))
}
Push-Location -LiteralPath $repo
try {
    Check 'docker' ($dockerArgs + @('pull', '--quiet', $phpImage))
    Php 'scripts/check-php.php'
    # PHP code style (.php-cs-fixer.dist.php); "fix" instead of "check" applies it.
    Check 'docker' ($dockerArgs + @('run','--rm','-v',"${repo}:/code:ro",'-w','/code',$phpStyleImage,'check','--using-cache=no','--show-progress=none'))
    foreach ($check in @('check:js','lint:js','check:docs','check:version','check:translations','check:api','test:browser')) { Check 'npm' @('run',$check) }
    Php 'tests/php/run.php'
    # The service tests run in the service image itself, so the real ffmpeg is checked too.
    Check 'docker' ($dockerArgs + @('build', '--quiet', '-t', 'mrq-upload-service-test', 'upload-service/php'))
    Check 'docker' ($dockerArgs + @('run','--rm','-v',"${repo}:/workspace:ro",'-w','/workspace','--entrypoint','php','mrq-upload-service-test','upload-service/php/tests/run.php'))
} finally { Pop-Location }
