[CmdletBinding()]
param(
    [string]$PuttySession = 'sesh',
    [string]$RemoteHost = '213.254.181.35',
    [string]$RemoteUser = 'sam',
    [string]$PresetPassword = '!Cessna172',
    [ValidateSet('none', 'inspect', 'dry-run', 'apply')]
    [string]$RotaImportMode = 'none',
    [switch]$UsePageant
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'

function Find-PuttyTool([string]$Name) {
    $command = Get-Command $Name -ErrorAction SilentlyContinue
    if ($command) { return $command.Source }

    $candidate = Join-Path $env:ProgramFiles "PuTTY\$Name"
    if (Test-Path -LiteralPath $candidate) { return $candidate }

    throw "$Name was not found. Install PuTTY or add its folder to PATH."
}

function Invoke-Checked([string]$FilePath, [string[]]$Arguments) {
    & $FilePath @Arguments

    if ($LASTEXITCODE -ne 0) {
        throw "$(Split-Path -Leaf $FilePath) failed with exit code $LASTEXITCODE."
    }
}

$projectRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$plink = Find-PuttyTool 'plink.exe'
$pscp = Find-PuttyTool 'pscp.exe'
$tar = (Get-Command tar.exe -ErrorAction Stop).Source

$temporaryRoot = Join-Path (
    [IO.Path]::GetTempPath()
) ("erc-hub-publish-" + [Guid]::NewGuid().ToString('N'))

$archive = Join-Path $temporaryRoot 'erc-hub-release.tar.gz'
$checksum = Join-Path $temporaryRoot 'erc-hub-release.sha256'
$passwordFile = Join-Path $temporaryRoot 'ssh-password.txt'
$remoteCommandFile = Join-Path $temporaryRoot 'publish-command.txt'
$schedulerCommandFile = Join-Path $temporaryRoot 'schedule-background-maintenance.txt'
$imageUploadCommandFile = Join-Path $temporaryRoot 'configure-message-image-uploads.txt'
$noticeImportCommandFile = Join-Path $temporaryRoot 'import-notice-board-followup.txt'
$reportsImportCommandFile = Join-Path $temporaryRoot 'import-reports-archive.txt'
$rotaImportCommandFile = Join-Path $temporaryRoot 'import-rota-workbook.txt'

New-Item -ItemType Directory -Path $temporaryRoot -Force | Out-Null

try {
    Write-Host 'Checking ERC Hub JavaScript...' -ForegroundColor Cyan

    $node = Get-Command node.exe -ErrorAction SilentlyContinue

    if ($node) {
        Get-ChildItem `
            -LiteralPath (Join-Path $projectRoot 'public\assets') `
            -Filter '*.js' `
            -File |
        ForEach-Object {
            Invoke-Checked $node.Source @(
                '--check',
                $_.FullName
            )
        }
    }
    else {
        Write-Host `
            'Node.js is not installed; server-side validation will still run.' `
            -ForegroundColor Yellow
    }

    Write-Host 'Packaging the release...' -ForegroundColor Cyan

    Push-Location $projectRoot

    try {
        Invoke-Checked $tar @(
            '-czf', $archive,
            '--exclude=./.git',
            '--exclude=./config/config.php',
            '--exclude=./runtime',
            '--exclude=__pycache__',
            '--exclude=*.pyc',
            '.'
        )
    }
    finally {
        Pop-Location
    }

    $hashAlgorithm = [System.Security.Cryptography.SHA256]::Create()
    $archiveStream = [IO.File]::OpenRead($archive)
    try {
        $hash = [BitConverter]::ToString(
            $hashAlgorithm.ComputeHash($archiveStream)
        ).Replace('-', '').ToLowerInvariant()
    }
    finally {
        $archiveStream.Dispose()
        $hashAlgorithm.Dispose()
    }

    [IO.File]::WriteAllText(
        $checksum,
        "$hash  erc-hub-release.tar.gz`n",
        [Text.UTF8Encoding]::new($false)
    )

    [IO.File]::WriteAllText(
        $remoteCommandFile,
        "sudo -n /usr/local/sbin/publish-erc-hub`n",
        [Text.UTF8Encoding]::new($false)
    )

    $schedulerSetup = @'
set -eu
marker='# ERC Hub leave replenishment scheduler'
cron_line="* * * * * /usr/bin/curl --fail --silent --show-error --max-time 20 --resolve 'www.erchub.co.uk:443:127.0.0.1' https://www.erchub.co.uk/internal/leave-replenishments >/dev/null 2>&1; /usr/bin/curl --fail --silent --show-error --max-time 20 --resolve 'www.erchub.co.uk:443:127.0.0.1' https://www.erchub.co.uk/internal/message-image-cleanup >/dev/null 2>&1; /usr/bin/curl --fail --silent --show-error --max-time 20 --resolve 'www.erchub.co.uk:443:127.0.0.1' https://www.erchub.co.uk/internal/appraisal-meeting-reminders >/dev/null 2>&1; /usr/bin/curl --fail --silent --show-error --max-time 20 --resolve 'www.erchub.co.uk:443:127.0.0.1' https://www.erchub.co.uk/internal/custom-notifications >/dev/null 2>&1 # ERC Hub leave replenishment scheduler"
temporary_crontab="$(mktemp)"
trap 'rm -f "$temporary_crontab"' EXIT
if crontab -l >/dev/null 2>&1; then
    crontab -l | grep -Fv "$marker" > "$temporary_crontab" || true
fi
printf '%s\n' "$cron_line" >> "$temporary_crontab"
crontab "$temporary_crontab"
echo 'Minute-accurate leave, image-cleanup, appraisal and custom-notification scheduler installed.'
'@ -replace "`r`n", "`n"

    [IO.File]::WriteAllText(
        $schedulerCommandFile,
        $schedulerSetup + "`n",
        [Text.UTF8Encoding]::new($false)
    )

    [IO.File]::WriteAllText(
        $imageUploadCommandFile,
        "sudo -n /bin/bash /var/www/erc/deploy/server/configure-message-image-uploads 2>/dev/null || sudo -S -p '' /bin/bash /var/www/erc/deploy/server/configure-message-image-uploads`n",
        [Text.UTF8Encoding]::new($false)
    )

    [IO.File]::WriteAllText(
        $noticeImportCommandFile,
        "sudo -n /usr/bin/php /var/www/erc/deploy/server/import-notice-board-followup.php '/home/sam/Desktop/ERC Files/server/server_config.json' 2>/dev/null || sudo -S -p '' /usr/bin/php /var/www/erc/deploy/server/import-notice-board-followup.php '/home/sam/Desktop/ERC Files/server/server_config.json'`n",
        [Text.UTF8Encoding]::new($false)
    )

    [IO.File]::WriteAllText(
        $reportsImportCommandFile,
        "sudo -n /usr/bin/php /var/www/erc/deploy/server/import-reports-archive.php '/home/sam/Desktop/ERC Files/server/server_config.json' --apply 2>/dev/null || sudo -S -p '' /usr/bin/php /var/www/erc/deploy/server/import-reports-archive.php '/home/sam/Desktop/ERC Files/server/server_config.json' --apply`n",
        [Text.UTF8Encoding]::new($false)
    )

    if ($RotaImportMode -ne 'none') {
        [IO.File]::WriteAllText(
            $rotaImportCommandFile,
            "sudo -n /usr/bin/php /var/www/erc/deploy/server/import-rota-workbook.php --$RotaImportMode 2>/dev/null || sudo -S -p '' /usr/bin/php /var/www/erc/deploy/server/import-rota-workbook.php --$RotaImportMode`n",
            [Text.UTF8Encoding]::new($false)
        )
    }

    $connectionArguments = @(
        '-batch',
        '-load', $PuttySession,
        '-l', $RemoteUser
    )

    if (-not $UsePageant) {
        $plainPassword = $PresetPassword

        if ([string]::IsNullOrWhiteSpace($plainPassword)) {
            $securePassword = Read-Host `
                "SSH password for $RemoteUser@$RemoteHost" `
                -AsSecureString

            $pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR(
                $securePassword
            )

            try {
                $plainPassword = (
                    [Runtime.InteropServices.Marshal]::PtrToStringBSTR(
                        $pointer
                    )
                )
            }
            finally {
                if ($pointer -ne [IntPtr]::Zero) {
                    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR(
                        $pointer
                    )
                }

                $securePassword = $null
            }
        }

        try {
            [IO.File]::WriteAllText(
                $passwordFile,
                $plainPassword,
                [Text.UTF8Encoding]::new($false)
            )

            $identity = (
                [Security.Principal.WindowsIdentity]::GetCurrent()
            ).Name

            & icacls.exe `
                $passwordFile `
                '/inheritance:r' `
                '/grant:r' `
                "${identity}:(F)" |
            Out-Null

            if ($LASTEXITCODE -ne 0) {
                throw 'Could not secure the temporary password file.'
            }

            $connectionArguments += @(
                '-pwfile',
                $passwordFile
            )
        }
        finally {
            $plainPassword = $null
        }
    }

    Write-Host 'Uploading the checked release...' -ForegroundColor Cyan

    $remoteTarget = (
        "${RemoteUser}@${RemoteHost}:/home/${RemoteUser}/.erc-hub-upload/"
    )

    Invoke-Checked $pscp (
        $connectionArguments + @(
            $archive,
            $checksum,
            $remoteTarget
        )
    )

    Write-Host `
        'Publishing, migrating and checking the live site...' `
        -ForegroundColor Cyan

    $publishArguments = $connectionArguments + @(
        '-m',
        $remoteCommandFile,
        $RemoteHost
    )

    $previousErrorActionPreference = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'

    try {
        $publishOutput = @(
            & $plink @publishArguments 2>&1
        )

        $publishExitCode = $LASTEXITCODE
    }
    finally {
        $ErrorActionPreference = $previousErrorActionPreference
    }

    $publishLines = @(
        $publishOutput |
        ForEach-Object {
            $_.ToString()
        }
    )

    $publishLines |
    ForEach-Object {
        Write-Host $_
    }

    if ($publishExitCode -ne 0) {
        throw "The server publisher failed with exit code $publishExitCode."
    }

    if (
        ($publishLines -join "`n") -notmatch
        [Regex]::Escape("Release SHA-256: $hash")
    ) {
        throw 'The server did not confirm that it published this exact release.'
    }

    Write-Host 'Applying the private-message image upload limits...' -ForegroundColor Cyan
    $sudoInput = if (Test-Path -LiteralPath $passwordFile) {
        [IO.File]::ReadAllText($passwordFile) + "`n"
    }
    else {
        $secureSudoPassword = Read-Host "Sudo password for $RemoteUser@$RemoteHost" -AsSecureString
        $sudoPointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secureSudoPassword)
        try {
            [Runtime.InteropServices.Marshal]::PtrToStringBSTR($sudoPointer) + "`n"
        }
        finally {
            if ($sudoPointer -ne [IntPtr]::Zero) {
                [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($sudoPointer)
            }
            $secureSudoPassword = $null
        }
    }
    try {
        $previousErrorActionPreference = $ErrorActionPreference
        $ErrorActionPreference = 'Continue'
        $imageUploadArguments = $connectionArguments + @(
            '-m',
            $imageUploadCommandFile,
            $RemoteHost
        )
        try {
            $configurationOutput = @(
                $sudoInput | & $plink @imageUploadArguments 2>&1
            )
            $configurationExitCode = $LASTEXITCODE
        }
        finally {
            $ErrorActionPreference = $previousErrorActionPreference
        }
        $configurationOutput | ForEach-Object { Write-Host $_.ToString() }
        if ($configurationExitCode -ne 0) {
            throw "The server upload configuration failed with exit code $configurationExitCode."
        }

        Write-Host 'Importing the Notice Board follow-up...' -ForegroundColor Cyan
        $noticeImportArguments = $connectionArguments + @(
            '-m',
            $noticeImportCommandFile,
            $RemoteHost
        )
        $previousErrorActionPreference = $ErrorActionPreference
        $ErrorActionPreference = 'Continue'
        try {
            $noticeImportOutput = @(
                $sudoInput | & $plink @noticeImportArguments 2>&1
            )
            $noticeImportExitCode = $LASTEXITCODE
        }
        finally {
            $ErrorActionPreference = $previousErrorActionPreference
        }
        $noticeImportOutput | ForEach-Object { Write-Host $_.ToString() }
        if ($noticeImportExitCode -ne 0) {
            throw "The Notice Board follow-up import failed with exit code $noticeImportExitCode."
        }

        Write-Host 'Importing the archived Word reports...' -ForegroundColor Cyan
        $reportsImportArguments = $connectionArguments + @(
            '-m',
            $reportsImportCommandFile,
            $RemoteHost
        )
        $previousErrorActionPreference = $ErrorActionPreference
        $ErrorActionPreference = 'Continue'
        try {
            $reportsImportOutput = @(
                $sudoInput | & $plink @reportsImportArguments 2>&1
            )
            $reportsImportExitCode = $LASTEXITCODE
        }
        finally {
            $ErrorActionPreference = $previousErrorActionPreference
        }
        $reportsImportOutput | ForEach-Object { Write-Host $_.ToString() }
        if ($reportsImportExitCode -ne 0) {
            throw "The Word reports import failed with exit code $reportsImportExitCode."
        }
        if ($RotaImportMode -ne 'none') {
            Write-Host "Checking the 2026 rota import ($RotaImportMode)..." -ForegroundColor Cyan
            $rotaImportArguments = $connectionArguments + @('-m', $rotaImportCommandFile, $RemoteHost)
            $previousErrorActionPreference = $ErrorActionPreference
            $ErrorActionPreference = 'Continue'
            try {
                $rotaImportOutput = @($sudoInput | & $plink @rotaImportArguments 2>&1)
                $rotaImportExitCode = $LASTEXITCODE
            }
            finally {
                $ErrorActionPreference = $previousErrorActionPreference
            }
            $rotaImportOutput | ForEach-Object { Write-Host $_.ToString() }
            if ($rotaImportExitCode -ne 0) {
                throw "The 2026 rota import ($RotaImportMode) failed with exit code $rotaImportExitCode."
            }
        }
    }
    finally {
        $sudoInput = $null
    }

    Write-Host 'Ensuring the background maintenance scheduler is active...' -ForegroundColor Cyan
    Invoke-Checked $plink (
        $connectionArguments + @(
            '-m',
            $schedulerCommandFile,
            $RemoteHost
        )
    )

    Write-Host ''
    Write-Host 'ERC Hub is live:' -ForegroundColor Green
    Write-Host 'https://www.erchub.co.uk' -ForegroundColor Green
}
finally {
    if (Test-Path -LiteralPath $temporaryRoot) {
        $resolvedTemporaryRoot = [IO.Path]::GetFullPath(
            $temporaryRoot
        )

        $resolvedSystemTemporaryRoot = [IO.Path]::GetFullPath(
            [IO.Path]::GetTempPath()
        )

        $safePrefix = (
            $resolvedSystemTemporaryRoot.TrimEnd(
                [IO.Path]::DirectorySeparatorChar
            ) +
            [IO.Path]::DirectorySeparatorChar
        )

        if (
            -not $resolvedTemporaryRoot.StartsWith(
                $safePrefix,
                [StringComparison]::OrdinalIgnoreCase
            ) -or
            -not (
                Split-Path -Leaf $resolvedTemporaryRoot
            ).StartsWith(
                'erc-hub-publish-',
                [StringComparison]::Ordinal
            )
        ) {
            throw "Refusing to clean an unexpected temporary path: $resolvedTemporaryRoot"
        }

        Remove-Item `
            -LiteralPath $resolvedTemporaryRoot `
            -Recurse `
            -Force
    }
}
