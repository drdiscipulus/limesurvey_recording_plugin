# SPDX-License-Identifier: GPL-3.0-only

param(
    [string] $OutputDirectory = "dist",
    [string] $Version = ""
)

$ErrorActionPreference = "Stop"

$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot "..")).Path
$versionFile = Join-Path $repoRoot "VERSION"
if ($Version -eq "") {
    if (-not (Test-Path -LiteralPath $versionFile -PathType Leaf)) {
        throw "Missing VERSION file: $versionFile"
    }
    $Version = (Get-Content -LiteralPath $versionFile -Raw).Trim()
}
if ($Version -notmatch '^\d+\.\d+\.\d+$') {
    throw "Version must use semantic version form MAJOR.MINOR.PATCH: $Version"
}
$distPath = Join-Path $repoRoot $OutputDirectory
$licensePath = Join-Path $repoRoot "LICENSE"

if (-not (Test-Path -LiteralPath $licensePath -PathType Leaf)) {
    throw "Missing repository LICENSE: $licensePath"
}

New-Item -ItemType Directory -Force -Path $distPath | Out-Null
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

function Add-ArchiveFile {
    param(
        [Parameter(Mandatory = $true)]
        [System.IO.Compression.ZipArchive] $Archive,

        [Parameter(Mandatory = $true)]
        [string] $SourcePath,

        [Parameter(Mandatory = $true)]
        [string] $EntryName
    )

    [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
        $Archive,
        [System.IO.Path]::GetFullPath($SourcePath),
        $EntryName.Replace("\", "/"),
        [System.IO.Compression.CompressionLevel]::Optimal
    ) | Out-Null
}

function Add-ArchiveDirectory {
    param(
        [Parameter(Mandatory = $true)]
        [System.IO.Compression.ZipArchive] $Archive,

        [Parameter(Mandatory = $true)]
        [string] $SourcePath,

        [string] $EntryRoot = "",

        [string[]] $AllowedRelativePathPatterns = @()
    )

    $sourceFullPath = [System.IO.Path]::GetFullPath($SourcePath)
    $sourcePrefix = $sourceFullPath.TrimEnd(
        [System.IO.Path]::DirectorySeparatorChar,
        [System.IO.Path]::AltDirectorySeparatorChar
    ) + [System.IO.Path]::DirectorySeparatorChar

    $files = Get-ChildItem -LiteralPath $sourceFullPath -Recurse -Force -File | Where-Object {
        $_.Name -notin @(".DS_Store", "Thumbs.db", ".env") -and
        $_.FullName.Substring($sourcePrefix.Length) -notmatch "(^|[\\/])(node_modules|dist|test-results|playwright-report)[\\/]"
    }

    foreach ($file in $files) {
        $relativePath = $file.FullName.Substring($sourcePrefix.Length)
        $relativeEntryName = $relativePath.Replace("\", "/")
        if ($AllowedRelativePathPatterns.Count -gt 0) {
            $isAllowed = $false
            foreach ($pattern in $AllowedRelativePathPatterns) {
                if ($relativeEntryName -match $pattern) {
                    $isAllowed = $true
                    break
                }
            }
            if (-not $isAllowed) {
                continue
            }
        }

        $entryName = $relativeEntryName
        if ($EntryRoot -ne "") {
            $entryName = $EntryRoot.TrimEnd("/") + "/" + $entryName
        }
        Add-ArchiveFile -Archive $Archive -SourcePath $file.FullName -EntryName $entryName
    }
}

function New-ComponentArchive {
    param(
        [Parameter(Mandatory = $true)]
        [string] $SourcePath,

        [Parameter(Mandatory = $true)]
        [string] $ZipPath,

        [string] $RootName = ""
    )

    if (Test-Path -LiteralPath $ZipPath) {
        Remove-Item -LiteralPath $ZipPath -Force
    }

    $archive = [System.IO.Compression.ZipFile]::Open(
        $ZipPath,
        [System.IO.Compression.ZipArchiveMode]::Create
    )

    try {
        Add-ArchiveDirectory -Archive $archive -SourcePath $SourcePath -EntryRoot $RootName
        $licenseEntry = if ($RootName -eq "") { "LICENSE" } else { "$RootName/LICENSE" }
        Add-ArchiveFile -Archive $archive -SourcePath $licensePath -EntryName $licenseEntry
    }
    finally {
        $archive.Dispose()
    }
}

# The archives must contain every tracked file of the plugin and of the
# deployment directories: they are needed at runtime, for building the image
# or by the documentation.
$pluginPrefix = "plugin/MediaRecordingQuestion/"
$pluginRuntimeFiles = @(git -C $repoRoot ls-files -- $pluginPrefix | ForEach-Object { $_.Substring($pluginPrefix.Length) })
if ($pluginRuntimeFiles.Count -eq 0) {
    throw "No tracked plugin files found under $pluginPrefix"
}
$deploymentFiles = @(git -C $repoRoot ls-files -- "upload-service/" "deploy/" "dev/demo/" "docs/")
if ($deploymentFiles.Count -eq 0) {
    throw "No tracked deployment files found"
}

$componentArtifacts = @(
    @{
        Name = "MediaRecordingQuestion-$Version.zip"
        Source = "plugin/MediaRecordingQuestion"
        RootName = ""
    }
)

foreach ($artifact in $componentArtifacts) {
    $sourcePath = Join-Path $repoRoot $artifact.Source
    if (-not (Test-Path -LiteralPath $sourcePath -PathType Container)) {
        throw "Missing source path: $sourcePath"
    }

    $zipPath = Join-Path $distPath $artifact.Name
    New-ComponentArchive -SourcePath $sourcePath -ZipPath $zipPath -RootName $artifact.RootName
    Write-Host "Created $zipPath"
}

$deploymentName = "media-recording-deployment-$Version.zip"
$deploymentPath = Join-Path $distPath $deploymentName
if (Test-Path -LiteralPath $deploymentPath) {
    Remove-Item -LiteralPath $deploymentPath -Force
}

$deploymentRoot = "media-recording-deployment-$Version"
$deploymentArchive = [System.IO.Compression.ZipFile]::Open(
    $deploymentPath,
    [System.IO.Compression.ZipArchiveMode]::Create
)

try {
    Add-ArchiveDirectory `
        -Archive $deploymentArchive `
        -SourcePath (Join-Path $repoRoot "upload-service") `
        -EntryRoot "$deploymentRoot/upload-service" `
        -AllowedRelativePathPatterns @(
            '^openapi\.yaml$',
            '^examples/[^/]+\.json$',
            '^php/(?:Dockerfile|php\.ini|apache\.conf|\.dockerignore)$',
            '^php/(?:bin|src|tests)/.*\.php$',
            '^php/public/(?:.*\.php|\.htaccess)$',
            '^php/var/\.gitignore$'
        )
    Add-ArchiveDirectory `
        -Archive $deploymentArchive `
        -SourcePath (Join-Path $repoRoot "deploy") `
        -EntryRoot "$deploymentRoot/deploy" `
        -AllowedRelativePathPatterns @(
            '^ubuntu-traefik-limesurvey/docker-compose\.(?:media-recording|media-recording-limesurvey|limesurvey-with-media-recording)\.yaml$',
            '^ubuntu-traefik-limesurvey/limesurvey-stack\.env\.example$',
            '^without-docker/[a-z-]+\.(?:conf|service|timer|env\.example)$'
        )
    Add-ArchiveDirectory `
        -Archive $deploymentArchive `
        -SourcePath (Join-Path $repoRoot "dev/demo") `
        -EntryRoot "$deploymentRoot/dev/demo" `
        -AllowedRelativePathPatterns @(
            '^\.env\.example$',
            '^docker-compose\.yml$',
            '^data/\.gitignore$'
        )
    Add-ArchiveDirectory `
        -Archive $deploymentArchive `
        -SourcePath (Join-Path $repoRoot "docs") `
        -EntryRoot "$deploymentRoot/docs" `
        -AllowedRelativePathPatterns @(
            '^README\.md$',
            '^(user|admin|developer)/[a-z-]+(\.de)?\.md$',
            '^developer/decisions/[a-z-]+\.md$',
            '^developer/decisions/README\.md$',
            '^images/[a-z-]+\.(?:png|svg)$'
        )

    foreach ($rootFile in @("VERSION", "README.md", "AGENTS.md", "LICENSE", "CHANGELOG.md", "SECURITY.md", "CONTRIBUTING.md", "MAINTAINING.md")) {
        $source = Join-Path $repoRoot $rootFile
        if (-not (Test-Path -LiteralPath $source -PathType Leaf)) {
            throw "Missing release file: $source"
        }
        Add-ArchiveFile -Archive $deploymentArchive -SourcePath $source -EntryName "$deploymentRoot/$rootFile"
    }
}
finally {
    $deploymentArchive.Dispose()
}
Write-Host "Created $deploymentPath"

$checksumPath = Join-Path $distPath "SHA256SUMS"
$artifactPaths = Get-ChildItem -LiteralPath $distPath -File -Filter "*-$Version.zip" | Sort-Object Name
$checksumLines = foreach ($artifactPath in $artifactPaths) {
    $hash = (Get-FileHash -LiteralPath $artifactPath.FullName -Algorithm SHA256).Hash.ToLowerInvariant()
    "$hash  $($artifactPath.Name)"
}
# LF endings: sha256sum --check rejects CRLF lines.
[System.IO.File]::WriteAllText($checksumPath, (($checksumLines -join "`n") + "`n"), [System.Text.UTF8Encoding]::new($false))
Write-Host "Created $checksumPath"

$requiredEntries = @{
    "MediaRecordingQuestion-$Version.zip" = @("LICENSE") + $pluginRuntimeFiles
    $deploymentName = @("$deploymentRoot/LICENSE") + @($deploymentFiles | ForEach-Object { "$deploymentRoot/$_" })
}

foreach ($archiveName in $requiredEntries.Keys) {
    $archivePath = Join-Path $distPath $archiveName
    $archive = [System.IO.Compression.ZipFile]::OpenRead($archivePath)
    try {
        $entryNames = @($archive.Entries | ForEach-Object { $_.FullName })
        foreach ($requiredEntry in $requiredEntries[$archiveName]) {
            if ($requiredEntry -notin $entryNames) {
                throw "$archiveName is missing required entry: $requiredEntry"
            }
        }
    }
    finally {
        $archive.Dispose()
    }
}

$deploymentArchiveForSafetyCheck = [System.IO.Compression.ZipFile]::OpenRead($deploymentPath)
try {
    $forbiddenEntryPatterns = @(
        '(^|/)\.env$',
        '(^|/)limesurvey-stack\.env$',
        '/dev/demo/data/(?!\.gitignore$)',
        '/dev/demo/tmp/',
        '/upload-service/php/var/(?!\.gitignore$)',
        '\.(?:db|sqlite|sqlite3|webm|mp4|ogg|wav|pem|key)$'
    )

    foreach ($entry in $deploymentArchiveForSafetyCheck.Entries) {
        foreach ($pattern in $forbiddenEntryPatterns) {
            if ($entry.FullName -match $pattern) {
                throw "$deploymentName contains a forbidden runtime or secret path: $($entry.FullName)"
            }
        }
    }
}
finally {
    $deploymentArchiveForSafetyCheck.Dispose()
}

Write-Host "Release package validation passed for version $Version"
