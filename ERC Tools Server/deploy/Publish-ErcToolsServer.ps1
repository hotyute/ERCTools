[CmdletBinding()]
param(
    [switch]$BuildOnly,
    [switch]$Preflight,
    [switch]$UsePageant,
    [ValidatePattern('^[\w .-]+$')]
    [string]$PuttySession = 'sesh'
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
Set-StrictMode -Version Latest

$remoteHost = '213.254.181.35'
$remoteUser = 'sam'
$hostKey = 'SHA256:GFagEPo+9ZEV/R1mCTqhe7aiHXqm70wMo/i3+BC0r8s'
$projectRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$projectFile = Join-Path $projectRoot 'ERC Tools Server.vcxproj'
$hubPublisher = Join-Path $projectRoot '..\ERC Hub\deploy\Publish-ErcHub.ps1'
$releaseId = [DateTime]::UtcNow.ToString('yyyyMMddTHHmmssZ') + '-' + [Guid]::NewGuid().ToString('N').Substring(0, 8)
$outputRoot = Join-Path $projectRoot "artifacts\server-publish\$releaseId"
$logFile = Join-Path $outputRoot 'publish.log'
$commandFile = Join-Path $outputRoot 'ssh-command.txt'
$sharePassword = $null

function Write-PublishLog([string]$Message) {
    Write-Host $Message
    Add-Content -LiteralPath $logFile -Value $Message -Encoding utf8
}

function Find-MsBuild {
    $vswhere = Join-Path ${env:ProgramFiles(x86)} 'Microsoft Visual Studio\Installer\vswhere.exe'
    if (Test-Path -LiteralPath $vswhere -PathType Leaf) {
        $path = & $vswhere -latest -products '*' -version '[17.0,18.0)' `
            -requires Microsoft.Component.MSBuild Microsoft.VisualStudio.Component.VC.Tools.x86.x64 `
            -find 'MSBuild\Current\Bin\amd64\MSBuild.exe' | Select-Object -First 1
        if ($path -and (Test-Path -LiteralPath $path -PathType Leaf)) { return $path }
    }
    throw 'Visual Studio 2022 MSBuild and the Desktop development with C++ tools are required.'
}

function Find-Plink {
    $command = Get-Command plink.exe -CommandType Application -ErrorAction SilentlyContinue | Select-Object -First 1
    if ($command) { return $command.Source }
    $path = Join-Path $env:ProgramFiles 'PuTTY\plink.exe'
    if (Test-Path -LiteralPath $path -PathType Leaf) { return $path }
    throw 'PuTTY plink.exe was not found. Install PuTTY or add it to PATH.'
}

function Get-Sha256([string]$Path) {
    $digest = [Security.Cryptography.SHA256]::Create()
    try {
        $stream = [IO.File]::OpenRead($Path)
        try {
            return [BitConverter]::ToString($digest.ComputeHash($stream)).Replace('-', '').ToLowerInvariant()
        }
        finally { $stream.Dispose() }
    }
    finally { $digest.Dispose() }
}

function Get-HubSshPassword {
    if (-not (Test-Path -LiteralPath $hubPublisher -PathType Leaf)) {
        throw 'No PuTTY key worked and the sibling Hub publisher was not found. Configure a PuTTY key for this server.'
    }

    # Inspect only the defaults. Dot-sourcing this file would publish the Hub.
    $tokens = $null
    $parseErrors = $null
    $ast = [System.Management.Automation.Language.Parser]::ParseFile($hubPublisher, [ref]$tokens, [ref]$parseErrors)
    if ($parseErrors.Count -or -not $ast.ParamBlock) {
        throw 'Could not read the Hub publisher SSH defaults.'
    }
    $defaults = @{}
    foreach ($parameter in $ast.ParamBlock.Parameters) {
        $name = $parameter.Name.VariablePath.UserPath
        if ($name -in @('RemoteHost', 'RemoteUser', 'PresetPassword') -and
            $parameter.DefaultValue -is [System.Management.Automation.Language.StringConstantExpressionAst]) {
            $defaults[$name] = $parameter.DefaultValue.Value
        }
    }
    if ($defaults['RemoteHost'] -cne $remoteHost -or $defaults['RemoteUser'] -cne $remoteUser) {
        throw 'The Hub preset is for a different SSH target. Refusing to use its password.'
    }
    if ([string]::IsNullOrWhiteSpace($defaults['PresetPassword'])) {
        throw 'The Hub publisher has no SSH password preset. Configure a PuTTY key or the existing Hub preset.'
    }
    if ($defaults['PresetPassword'] -match '[\x00\r\n]' -or [Text.Encoding]::UTF8.GetByteCount($defaults['PresetPassword']) -gt 1024) {
        throw 'The Hub SSH password preset must be a single line.'
    }
    $characters = $defaults['PresetPassword'].ToCharArray()
    $password = [Security.SecureString]::new()
    try {
        foreach ($character in $characters) { $password.AppendChar($character) }
        $password.MakeReadOnly()
        return $password
    }
    finally {
        [Array]::Clear($characters, 0, $characters.Length)
    }
}

function New-PrivatePasswordPipe([string]$Name) {
    $options = [IO.Pipes.PipeOptions]::Asynchronous
    if ($PSEdition -eq 'Desktop') {
        $security = New-Object IO.Pipes.PipeSecurity
        $security.SetAccessRuleProtection($true, $false)
        $sid = [Security.Principal.WindowsIdentity]::GetCurrent().User
        $rule = [IO.Pipes.PipeAccessRule]::new($sid, [IO.Pipes.PipeAccessRights]::FullControl, 'Allow')
        $security.AddAccessRule($rule)
        return [IO.Pipes.NamedPipeServerStream]::new($Name, 'Out', 1, 'Byte', $options, 0, 0, $security)
    }
    $options = $options -bor [IO.Pipes.PipeOptions]::CurrentUserOnly
    return [IO.Pipes.NamedPipeServerStream]::new($Name, 'Out', 1, 'Byte', $options)
}

function Invoke-Ubuntu([string]$Mode, [string]$Hash, [string]$Payload, [Security.SecureString]$Password) {
    if ($Mode -notin @('preflight', 'deploy') -or ($Mode -eq 'deploy' -and $Hash -notmatch '^[0-9a-f]{64}$')) {
        throw 'Invalid publisher request.'
    }
    # Wrap the helper in Bash explicitly, and leave stdin for the binary upload.
    $remoteCommand = 'exec /bin/bash -c "$(printf ''%s'' ''{0}'' | base64 -d)" -- {1} {2} {3}' -f
        $encodedHelper, $Mode, $releaseId, $(if ($Mode -eq 'deploy') { $Hash } else { '-' })
    [IO.File]::WriteAllText($commandFile, $remoteCommand + "`n", [Text.UTF8Encoding]::new($false))

    $arguments = @('-batch', '-load', $PuttySession, '-ssh', '-P', '22', '-l', $remoteUser, '-hostkey', $hostKey, '-T')
    $pipe = $null
    $process = $null
    $started = $false
    try {
        if ($Password) {
            # Supply the existing preset in memory: no plaintext file or command-line argument.
            $pipeName = 'erc-server-publish-' + [Guid]::NewGuid().ToString('N')
            $pipe = New-PrivatePasswordPipe $pipeName
            $connected = $pipe.WaitForConnectionAsync()
            $arguments += @('-noshare', '-noagent', '-pwfile', "\\.\pipe\$pipeName")
        }
        else {
            $arguments += '-share'
        }
        $arguments += @('-m', $commandFile, $remoteHost)
        $info = [Diagnostics.ProcessStartInfo]::new()
        $info.FileName = $plink
        # These arguments contain neither embedded quotes nor trailing backslashes.
        $info.Arguments = ($arguments | ForEach-Object { '"' + $_ + '"' }) -join ' '
        $info.UseShellExecute = $false
        $info.CreateNoWindow = $true
        $info.RedirectStandardInput = $true
        $info.RedirectStandardOutput = $true
        $info.RedirectStandardError = $true
        $process = [Diagnostics.Process]::new()
        $process.StartInfo = $info
        $started = $process.Start()
        if (-not $started) { throw 'Could not start PuTTY.' }
        $stdout = $process.StandardOutput.ReadToEndAsync()
        $stderr = $process.StandardError.ReadToEndAsync()

        if ($pipe) {
            $deadline = [DateTime]::UtcNow.AddSeconds(10)
            while (-not $connected.IsCompleted -and -not $process.HasExited -and [DateTime]::UtcNow -lt $deadline) {
                Start-Sleep -Milliseconds 50
            }
            if ($connected.IsCompleted) {
                [void]$connected.GetAwaiter().GetResult()
                $pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($Password)
                $bytes = $null
                try {
                    $bytes = [Text.Encoding]::UTF8.GetBytes([Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer))
                    $pipe.Write($bytes, 0, $bytes.Length)
                    $pipe.WriteByte(10)
                    $pipe.Flush()
                }
                finally {
                    if ($bytes) { [Array]::Clear($bytes, 0, $bytes.Length) }
                    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer)
                    $pipe.Dispose()
                    $pipe = $null
                }
            }
            elseif (-not $process.HasExited) {
                throw 'PuTTY did not open its private password pipe.'
            }
        }

        $uploadFailed = $false
        try {
            if ($Payload -and -not $process.HasExited) {
                $upload = $process.StandardInput.WriteLineAsync($Payload)
                if (-not $upload.Wait(40000)) { throw 'The upload timed out.' }
            }
        }
        catch {
            # A remote preflight or authentication failure can close the pipe
            # early. Keep the server's error message for the caller.
            $uploadFailed = $true
        }
        finally {
            try { $process.StandardInput.Close() } catch { $uploadFailed = $true }
        }
        if (-not $process.WaitForExit(120000)) {
            throw 'Timed out waiting for Ubuntu. Check the server publish log before retrying.'
        }
        if ($uploadFailed -and $process.ExitCode -eq 0) {
            throw 'The upload stream closed before completing.'
        }
        return [pscustomobject]@{
            ExitCode = $process.ExitCode
            Output = $stdout.GetAwaiter().GetResult().Trim()
            Error = $stderr.GetAwaiter().GetResult().Trim()
        }
    }
    finally {
        if ($pipe) { $pipe.Dispose() }
        if ($process) {
            if ($started -and -not $process.HasExited) { $process.Kill() }
            $process.Dispose()
        }
    }
}

function Write-SshResult($Result) {
    if ($Result.Output) { Write-PublishLog $Result.Output }
    if ($Result.Error) { Write-PublishLog $Result.Error }
}

try {
    if ($BuildOnly -and $Preflight) { throw 'Use either -BuildOnly or -Preflight, not both.' }
    New-Item -ItemType Directory -Path $outputRoot | Out-Null
    Write-PublishLog "Release log: $logFile"

    if (-not $Preflight) {
        $msbuild = Find-MsBuild
        $binaryRoot = Join-Path $outputRoot 'release'
        $objectRoot = Join-Path $outputRoot 'obj'
        Write-PublishLog 'Building ERC Tools Server (VS2022 Release x64)...'
        & $msbuild $projectFile /nologo /m /v:minimal /t:Build /p:Configuration=Release /p:Platform=x64 `
            "/p:OutDir=$binaryRoot/" "/p:IntDir=$objectRoot/" | ForEach-Object { Write-PublishLog $_ }
        if ($LASTEXITCODE -ne 0) { throw "MSBuild failed with exit code $LASTEXITCODE." }
        $binary = Join-Path $binaryRoot 'ERC Tools Server.exe'
        $hash = Get-Sha256 $binary
        Write-PublishLog "Built SHA-256: $hash"
        if ($BuildOnly) {
            Write-PublishLog "Build only; no server changes. Executable: $binary"
            exit 0
        }
    }

    $plink = Find-Plink
    $helper = [IO.File]::ReadAllText((Join-Path $PSScriptRoot 'publish-erc-tools-server.sh')).Replace("`r`n", "`n")
    $encodedHelper = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($helper))
    Write-PublishLog "Checking the ERC Tools server on $remoteHost..."
    $check = Invoke-Ubuntu 'preflight' '-' '' $null
    $authFailure = $check.Error -match 'Cannot answer interactive prompts in batch mode|Access denied|authentication methods|Server refused our key'
    if ($check.ExitCode -ne 0 -and $authFailure -and -not $UsePageant) {
        $sharePassword = Get-HubSshPassword
        $check = Invoke-Ubuntu 'preflight' '-' '' $sharePassword
    }
    Write-SshResult $check
    if ($check.ExitCode -ne 0 -or -not $check.Output.Contains('ERC Tools preflight: OK')) {
        throw 'Ubuntu preflight failed. The live executable was not replaced.'
    }
    if ($Preflight) {
        Write-PublishLog 'Preflight only; no files were installed and no service was restarted.'
        exit 0
    }

    Write-PublishLog 'Publishing the verified build and restarting ERC Tools...'
    $payload = [Convert]::ToBase64String([IO.File]::ReadAllBytes($binary))
    $result = Invoke-Ubuntu 'deploy' $hash $payload $sharePassword
    Write-SshResult $result
    if ($result.ExitCode -ne 0 -or -not $result.Output.Contains("Release SHA-256: $hash")) {
        throw 'Ubuntu did not confirm this release. See the server result above before retrying.'
    }
    Write-PublishLog 'ERC Tools is live and healthy.'
}
catch {
    $message = "Publish failed: $($_.Exception.Message)"
    if (Test-Path -LiteralPath $outputRoot -PathType Container) { Write-PublishLog $message }
    [Console]::Error.WriteLine("$message`nLog: $logFile")
    exit 1
}
finally {
    if ($sharePassword) { $sharePassword.Dispose() }
}
