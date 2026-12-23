# SPDX-License-Identifier: GPL-3.0-only

param(
    [int] $Port = 8187,
    [string] $DockerContext = '',
    [switch] $Fresh,
    [switch] $UsePackages,
    # Another LimeSurvey 7 image (e.g. a newer release before it becomes the pin)
    # and a separate project name, so its volumes never mix with the default stack.
    [string] $LimeSurveyImage = 'martialblog/limesurvey:7.12.1-261125-apache',
    [string] $Project = 'mrq-quality-ls7'
)
# Runs the plugin against a real, disposable LimeSurvey 7 stack (project
# mrq-quality-ls7): installs the plugin, walks a fixture survey in a
# browser and audits the stored responses, metadata and media.
$ErrorActionPreference = 'Stop'
$repo = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
if ($LimeSurveyImage -notmatch '^martialblog/limesurvey:7[\w.-]*$') { throw 'Use a martialblog/limesurvey:7 image.' }
if ($Project -notmatch '^mrq-[a-z0-9-]+$') { throw 'Use a project name starting with mrq-.' }
$limesurveyImage = $LimeSurveyImage
$project = $Project
$secret = 'local-ls7-only-synthetic-signing-secret-2026'
if ($Port -lt 1024 -or $Port -gt 65534) { throw 'Use a localhost port between 1024 and 65534.' }
$base = "http://localhost:$Port"
$uploadPort = $Port + 1
$dockerArgs = @()
if ($DockerContext) { $dockerArgs += @('--context', $DockerContext) }

function Invoke-Checked([string] $Program, [string[]] $Arguments) {
    & $Program @Arguments
    if ($LASTEXITCODE -ne 0) { throw "$Program failed with exit code $LASTEXITCODE" }
}
function Invoke-Compose([string[]] $Arguments) { Invoke-Checked 'docker' ($script:composeArgs + $Arguments) }
function Invoke-Fixture([string[]] $Arguments) {
    Invoke-Compose (@('exec', '-T', '-e', 'YII_CONSOLE_COMMANDS=/workspace/tests/integration', 'limesurvey', 'php', 'application/commands/console.php', 'testfixture') + $Arguments)
}
function Ensure-Fixture([string] $Kind, [int] $SurveyId) {
    $exists = (Invoke-Fixture @('exists', "--sid=$SurveyId")) -join ''
    if ($exists.Trim() -ne '1') { Invoke-Fixture @('seed', "--kind=$Kind") | Out-Host }
}

# Source directories, or the extracted release ZIPs with -UsePackages.
function Get-Inputs {
    if (!$UsePackages) {
        return @{ Plugin = "$repo/plugin/MediaRecordingQuestion"; UploadService = "$repo/upload-service/php" }
    }
    $staging = Join-Path $repo ('test-results/package-inputs/' + [Guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path $staging -Force | Out-Null
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    & (Join-Path $repo 'scripts/package-release.ps1') | Out-Host
    $version = (Get-Content -LiteralPath (Join-Path $repo 'VERSION') -Raw).Trim()
    [IO.Compression.ZipFile]::ExtractToDirectory((Join-Path $repo "dist/MediaRecordingQuestion-$version.zip"), (Join-Path $staging 'plugin'))
    [IO.Compression.ZipFile]::ExtractToDirectory((Join-Path $repo "dist/media-recording-deployment-$version.zip"), $staging)
    return @{ Plugin = (Join-Path $staging 'plugin'); UploadService = (Join-Path $staging "media-recording-deployment-$version/upload-service/php") }
}

function Write-StackFile {
    $inputs = Get-Inputs
    $mounts = @(
        'upload:/var/www/html/upload', 'config:/var/www/html/application/config', "${repo}:/workspace:ro",
        "$($inputs.Plugin):/var/www/html/upload/plugins/MediaRecordingQuestion:ro"
    )
    $environment = @{
        DB_TYPE = 'mysql'; DB_HOST = 'db'; DB_NAME = 'limesurvey'; DB_USERNAME = 'limesurvey'; DB_PASSWORD = 'local-test-db'
        ADMIN_USER = 'admin'; ADMIN_PASSWORD = 'ls7-local-admin'; ADMIN_NAME = 'Local plugin test'; ADMIN_EMAIL = 'admin@example.test'
        PUBLIC_URL = $base; LISTEN_PORT = 8080; DEBUG = 1; PLUGIN_TEST_STACK = 1
        MEDIA_RECORDING_DEFAULT_UPLOAD_ENDPOINT = "http://localhost:$uploadPort/api/v1/recordings"
        MEDIA_RECORDING_UPLOAD_SIGNING_SECRET = $secret
        MEDIA_RECORDING_SERVICE_INTERNAL_URL = 'http://upload-service'
    }
    $services = @{
        db = @{ image = 'mariadb:10.11'; environment = @{ MARIADB_ROOT_PASSWORD = 'local-test-root'; MARIADB_DATABASE = 'limesurvey'; MARIADB_USER = 'limesurvey'; MARIADB_PASSWORD = 'local-test-db' }; volumes = @('db:/var/lib/mysql'); healthcheck = @{ test = @('CMD', 'healthcheck.sh', '--connect', '--innodb_initialized'); interval = '5s'; timeout = '5s'; retries = 30 } }
        limesurvey = @{ image = $limesurveyImage; depends_on = @{ db = @{ condition = 'service_healthy' } }; environment = $environment; ports = @("127.0.0.1:${Port}:8080"); volumes = $mounts }
        'upload-service' = @{ build = $inputs.UploadService; ports = @("127.0.0.1:${uploadPort}:80"); volumes = @('recordings:/recordings', 'recording-state:/recording-state'); environment = @{ MEDIA_RECORDING_STORAGE_ROOT = '/recordings'; MEDIA_RECORDING_STATE_ROOT = '/recording-state'; MEDIA_RECORDING_ALLOWED_ORIGINS = $base; MEDIA_RECORDING_UPLOAD_SIGNING_SECRET = $secret; MEDIA_RECORDING_RETENTION_DAYS = 7; MEDIA_RECORDING_MIN_FREE_GB = '${MRQ_TEST_MIN_FREE_GB:-5}' } }
    }
    $volumes = @{ db = @{}; upload = @{}; config = @{}; recordings = @{}; 'recording-state' = @{} }
    $path = Join-Path $repo "test-results/$project.compose.json"
    [IO.File]::WriteAllText($path, (@{ name = $project; services = $services; volumes = $volumes } | ConvertTo-Json -Depth 12), (New-Object Text.UTF8Encoding($false)))
    return $path
}

# Refuse to touch anything but the disposable quality project and its volumes.
function Assert-DisposableStack {
    $resolved = ((Invoke-Compose @('config', '--format', 'json')) -join "`n") | ConvertFrom-Json
    if ($resolved.name -ne $project) { throw 'Unexpected test project.' }
    if ($resolved.services.limesurvey.environment.PLUGIN_TEST_STACK -ne '1' -or $resolved.services.limesurvey.environment.PUBLIC_URL -ne $base) { throw 'Unexpected test URL or missing local fixture marker.' }
    $allowed = @('db', 'upload', 'config', 'recordings', 'recording-state') | ForEach-Object { "${project}_$_" }
    foreach ($volume in $resolved.volumes.PSObject.Properties.Value) {
        if ($volume.external -or $volume.name -notin $allowed) { throw 'Unexpected test volume.' }
    }
}

function Wait-LimeSurvey {
    for ($attempt = 0; $attempt -lt 100; $attempt++) {
        try {
            $page = Invoke-WebRequest "$base/index.php/admin/authentication/sa/login" -UseBasicParsing -TimeoutSec 5
            if ($page.StatusCode -eq 200 -and $page.Content -match 'login_submit') { return }
        } catch { }
        Start-Sleep -Seconds 3
    }
    throw 'LimeSurvey did not initialize.'
}

Push-Location -LiteralPath $repo
try {
    New-Item -ItemType Directory -Force 'test-results/evidence' | Out-Null
    $stackFile = Write-StackFile
    $composeArgs = $dockerArgs + @('compose', '-f', $stackFile)
    Assert-DisposableStack
    if ($Fresh) { Invoke-Compose @('down', '-v', '--remove-orphans') }
    # Floating tags: test against the newest LimeSurvey 7 and PHP 8 images.
    Invoke-Compose @('pull', '--quiet', '--ignore-buildable')
    Invoke-Compose @('build', '--pull')
    Invoke-Compose @('up', '-d', '--remove-orphans')
    Wait-LimeSurvey

    $env:MRQ_TEST_URL = $base
    $env:MRQ_UPLOAD_URL = "http://127.0.0.1:$uploadPort"
    $env:MRQ_TEST_COMPOSE_ARGS = ConvertTo-Json -InputObject @($composeArgs) -Compress
    $env:LIMESURVEY_ADMIN_PASSWORD = 'ls7-local-admin'
    Invoke-Checked 'node' @('tests/integration/recording-walk.cjs', 'admin')
    Ensure-Fixture 'baseline' 700001
    Invoke-Checked 'node' @('tests/integration/recording-walk.cjs', 'baseline')
    Invoke-Fixture @('install') | Out-Host
    Ensure-Fixture 'recording' 700002
    Invoke-Checked 'node' @('tests/integration/recording-walk.cjs', 'recording')
    Invoke-Checked 'node' @('tests/integration/audit-recording.cjs')
    # Recordings page: LimeSurvey users with and without response permission.
    $env:RESEARCHER_PASSWORD = 'ls7-local-researcher'
    Invoke-Fixture @('users', "--password=$env:RESEARCHER_PASSWORD") | Out-Host
    Invoke-Checked 'node' @('tests/integration/recordings-page.cjs')
    # Recording questions created in LimeSurvey's new and classic editor.
    Invoke-Checked 'node' @('tests/integration/new-editor.cjs')
    Invoke-Checked 'node' @('tests/integration/classic-editor.cjs')
    Invoke-Checked 'node' @('tests/integration/question-types.cjs')
    # Disk protection (pause, banner, mail) and the orphan cleanup command.
    Invoke-Checked 'node' @('tests/integration/storage-pause.cjs')
    # Re-recorded answers: replaced takes go when the response is submitted.
    Invoke-Checked 'node' @('tests/integration/replaced-takes.cjs')
    # Tests that deactivate or fill their surveys run once per stack (-Fresh starts over):
    # many recordings, a deactivated survey and its next activation.
    if (((Invoke-Fixture @('exists', '--sid=690001')) -join '').Trim() -ne '1') {
        Invoke-Fixture @('seed', '--kind=runs') | Out-Host
        Invoke-Checked 'node' @('tests/integration/survey-runs.cjs')
    }
    # Survey settings that change how LimeSurvey stores or walks responses.
    if (((Invoke-Fixture @('exists', '--sid=680001')) -join '').Trim() -ne '1') {
        Invoke-Checked 'node' @('tests/integration/survey-variants.cjs')
    }
    # Other ways through a survey, and what authors do with responses.
    if (((Invoke-Fixture @('exists', '--sid=660001')) -join '').Trim() -ne '1') {
        Invoke-Checked 'node' @('tests/integration/respondent-paths.cjs')
        Invoke-Checked 'node' @('tests/integration/response-changes.cjs')
    }
    # 100 and 500 participants at once, then a failing upload service, then a real Traefik.
    if (((Invoke-Fixture @('exists', '--sid=690002')) -join '').Trim() -ne '1') {
        Invoke-Fixture @('seed', '--kind=crowd') | Out-Host
        Invoke-Checked 'node' @('tests/integration/crowd.cjs')
    }
    Invoke-Checked 'node' @('tests/integration/faults.cjs')
    Invoke-Checked 'node' @('tests/integration/behind-traefik.cjs')
    # The longest recording of every preset, and copied or imported surveys.
    Ensure-Fixture 'sizes' 690003
    Invoke-Checked 'node' @('tests/integration/largest-files.cjs')
    Invoke-Checked 'node' @('tests/integration/copied-survey.cjs')

    $env:MRQ_API_URL = "http://127.0.0.1:$uploadPort"
    $env:MRQ_TEST_ALLOWED_ORIGIN = $base
    $env:MRQ_TEST_SIGNING_SECRET = $secret
    Invoke-Checked 'npm' @('run', 'test:api')

    Invoke-Fixture @('diagnostics') | Out-Host
    [IO.File]::WriteAllText((Join-Path $repo 'test-results/LS7-runtime.json'), ((Invoke-Fixture @('evidence')) -join "`n"))
    Invoke-Compose @('ps')
    Write-Host "MediaRecordingQuestion integration passed ($base, packages=$UsePackages)."
} finally { Pop-Location }
