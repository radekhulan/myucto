#requires -Version 5.1
[CmdletBinding()]
param(
    [switch]$ExchangeOnly,
    [guid]$TenantId,
    [guid]$ClientId,
    [guid]$EnterpriseObjectId,
    [string]$MailboxAddress
)

$ErrorActionPreference = 'Stop'

function Read-RequiredText([string]$Prompt) {
    while ($true) {
        $answer = Read-Host $Prompt
        if ($null -eq $answer) { throw 'Vstup byl ukončen.' }
        if (-not [string]::IsNullOrWhiteSpace($answer)) { return $answer.Trim() }
        Write-Host 'Zadejte hodnotu.'
    }
}

function Read-MailboxAddress {
    while ($true) {
        $address = Read-RequiredText 'Primární e-mailová adresa schránky'
        try {
            $mailbox = [System.Net.Mail.MailAddress]::new($address)
            if ($mailbox.Address -eq $address) { return $mailbox.Address.ToLowerInvariant() }
        }
        catch [System.FormatException] {}
        Write-Host 'Zadejte samotnou e-mailovou adresu, například doklady@example.com.'
    }
}

function Read-YesNo([string]$Prompt) {
    while ($true) {
        $answer = Read-Host "$Prompt [a/N]"
        if ($null -eq $answer) { throw 'Vstup byl ukončen.' }
        switch ($answer.Trim().ToLowerInvariant()) {
            { $_ -in 'a', 'ano' } { return $true }
            { $_ -in '', 'n', 'ne' } { return $false }
        }
        Write-Host 'Zadejte a nebo n.'
    }
}

function Import-RequiredModule([string]$Name, [version]$MinimumVersion) {
    if (-not (Get-Module -ListAvailable -Name $Name | Where-Object { $_.Version -ge $MinimumVersion })) {
        if (-not (Read-YesNo "Chybí modul $Name. Nainstalovat jej z PowerShell Gallery pro vašeho uživatele?")) {
            throw "Pro pokračování je potřeba modul $Name."
        }
        Install-Module -Name $Name -MinimumVersion $MinimumVersion -Scope CurrentUser -Repository PSGallery
    }
    Import-Module -Name $Name -MinimumVersion $MinimumVersion
}

function Show-MyUctoSettings([guid]$VerifiedTenantId, [guid]$ApplicationClientId, [string]$Mailbox, [string]$SecretValue, [string]$Verification) {
    if (-not $SecretValue) { $SecretValue = 'Použijte hodnotu Value klíče pro tento Client ID.' }
    $values = [ordered]@{
        'Přihlášení k IMAP' = 'Microsoft 365 (OAuth 2.0)'
        'Tenant ID'        = $VerifiedTenantId
        'Client ID'        = $ApplicationClientId
        'Client Secret'    = $SecretValue
        'Adresa schránky'  = $Mailbox
    }
    Write-Host ''
    Write-Host 'MyÚčto: Peníze → Bankovní účty → Bankovní avíza a PDF z e-mailu → IMAP účet'
    Write-Host "Ověření připojení: $Verification"
    $values.GetEnumerator() | Format-Table -AutoSize -Wrap -Property @(
        @{ Label = 'Pole v MyÚčtu'; Expression = { $_.Key } }
        @{ Label = 'Co zadat'; Expression = { $_.Value } }
    ) | Out-String -Width 120 | Write-Host
    Write-Host 'U uloženého IMAP účtu nahraďte Client ID a Client Secret společně. Potom účet uložte a klikněte na Test.'
}

function New-MyUctoSecret([string]$ApplicationObjectId) {
    $app = Get-MgApplication -ApplicationId $ApplicationObjectId -Property PasswordCredentials
    $currentNames = @($app.PasswordCredentials | Where-Object {
        $_.EndDateTime -gt [datetime]::UtcNow
    } | Select-Object -ExpandProperty DisplayName)
    $secretName = 'MyÚčto IMAP'
    while ($secretName -in $currentNames) {
        Write-Host "Platný Client Secret s názvem '$secretName' už existuje."
        $secretName = Read-Host 'Pro vytvoření dalšího klíče zadejte nový název. Enter přeskočí vytvoření'
        if ([string]::IsNullOrWhiteSpace($secretName)) { return }
        $secretName = $secretName.Trim()
    }

    $lifetimes = @(24, 12, 6, 3)
    $credential = $null
    foreach ($months in $lifetimes) {
        try {
            $credential = Add-MgApplicationPassword -ApplicationId $ApplicationObjectId -PasswordCredential @{
                DisplayName = $secretName
                EndDateTime = [datetime]::UtcNow.AddMonths($months)
            }
            break
        }
        catch {
            if ($months -eq $lifetimes[-1]) { throw }
            Write-Warning "Entra odmítla Client Secret s platností $months měsíců, zkouším kratší. $($_.Exception.Message)"
        }
    }
    if ([string]::IsNullOrWhiteSpace($credential.SecretText)) {
        throw 'Microsoft Graph nevrátil hodnotu Client Secret. Před opakováním zkontrolujte klíče aplikace v Entra.'
    }
    return $credential
}

function Read-ImapReply([IO.StreamReader]$Reader, [IO.StreamWriter]$Writer, [string]$Tag) {
    $folderCount = 0
    while ($null -ne ($line = $Reader.ReadLine())) {
        if ($line.StartsWith('+')) { $Writer.WriteLine() }
        elseif ($line.StartsWith('* LIST ', [StringComparison]::OrdinalIgnoreCase)) { $folderCount++ }
        elseif ($line -match "^$Tag (OK|NO|BAD)\b") {
            return [pscustomobject]@{
                Status = $Matches[1].ToUpperInvariant()
                FolderCount = $folderCount
                AuthenticatedButNotConnected = $line -match 'User is authenticated but not connected'
            }
        }
    }
    throw 'Exchange ukončil spojení před odpovědí na příkaz IMAP.'
}

function Test-ExchangeImap([string]$Mailbox, [string]$AccessToken) {
    $hostName = 'outlook.office365.com'
    $connection = [Net.Sockets.TcpClient]::new()
    $tls = $null
    try {
        if (-not $connection.ConnectAsync($hostName, 993).Wait(8000)) {
            throw 'Vypršel čas pro spojení na port 993.'
        }
        $tls = [Net.Security.SslStream]::new($connection.GetStream(), $false)
        if (-not $tls.AuthenticateAsClientAsync($hostName).Wait(12000)) {
            throw 'Vypršel čas pro ověření TLS.'
        }
        $tls.ReadTimeout = 26000
        $tls.WriteTimeout = 8000
        $reader = [IO.StreamReader]::new($tls, [Text.Encoding]::ASCII)
        $writer = [IO.StreamWriter]::new($tls, [Text.Encoding]::ASCII)
        $writer.NewLine = "`r`n"
        $writer.AutoFlush = $true
        if ($reader.ReadLine() -notmatch '^\* OK\b') { throw 'Exchange nepotvrdil zahájení relace IMAP.' }

        $auth = 'user=' + $Mailbox + [char]1 + 'auth=Bearer ' + $AccessToken + [char]1 + [char]1
        $xoauth2 = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($auth))
        $writer.WriteLine("A001 AUTHENTICATE XOAUTH2 $xoauth2")
        $reply = Read-ImapReply $reader $writer 'A001'
        if ($reply.Status -ne 'OK') {
            $detail = if ($reply.AuthenticatedButNotConnected) { ' – User is authenticated but not connected' } else { '' }
            return [pscustomobject]@{
                Status = "Exchange odmítl přihlášení ($($reply.Status)$detail)."
                Retry = $reply.AuthenticatedButNotConnected
            }
        }

        $writer.WriteLine('A002 LIST "" "*"')
        $reply = Read-ImapReply $reader $writer 'A002'
        try { $writer.WriteLine('A003 LOGOUT') } catch {}
        $status = if ($reply.Status -eq 'OK') {
            "OK – přihlášení prošlo, Exchange vrátil $($reply.FolderCount) složek."
        } else {
            "Přihlášení prošlo, výpis složek selhal ($($reply.Status))."
        }
        return [pscustomobject]@{ Status = $status; Retry = $false }
    }
    catch {
        return [pscustomobject]@{ Status = 'Spojení TLS/IMAP na outlook.office365.com:993 se nepodařilo dokončit.'; Retry = $false }
    }
    finally {
        if ($tls) { $tls.Dispose() }
        $connection.Dispose()
    }
}

function Get-ImapTokenRoleStatus([string]$AccessToken) {
    $segments = $AccessToken.Split('.')
    if ($segments.Length -ne 3) { return }

    try {
        $payload = $segments[1].Replace('-', '+').Replace('_', '/')
        $payload = $payload.PadRight($payload.Length + (4 - $payload.Length % 4) % 4, '=')
        $claims = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($payload)) | ConvertFrom-Json
        return $claims.roles -contains 'IMAP.AccessAsApp'
    }
    catch { return }
}

function Test-MyUctoConnection([guid]$VerifiedTenantId, [guid]$ApplicationClientId, [string]$Mailbox, [string]$SecretValue) {
    $tokenUrl = "https://login.microsoftonline.com/$VerifiedTenantId/oauth2/v2.0/token"
    $body = @{
        grant_type = 'client_credentials'
        client_id = [string]$ApplicationClientId
        client_secret = $SecretValue
        scope = 'https://outlook.office365.com/.default'
    }

    $retryDelays = @(15, 30, 60, 90, 120, 120)
    for ($attempt = 0; $attempt -le $retryDelays.Count; $attempt++) {
        try {
            $token = Invoke-RestMethod -Method Post -Uri $tokenUrl -Body $body -ContentType 'application/x-www-form-urlencoded' `
                -MaximumRedirection 0 -TimeoutSec 12 -UseBasicParsing -Verbose:$false -Debug:$false
            if (-not $token.access_token) { return 'Microsoft Entra nevrátila přístupový token.' }
            $hasImapRole = Get-ImapTokenRoleStatus $token.access_token
            if ($hasImapRole -eq $false) {
                $result = [pscustomobject]@{ Status = 'Entra vydala token bez aplikační role IMAP.AccessAsApp.'; Retry = $true }
            }
            else {
                $result = Test-ExchangeImap $Mailbox $token.access_token
                if ($hasImapRole -eq $true) {
                    $result.Status = "Token obsahuje IMAP.AccessAsApp. $($result.Status)"
                }
            }
        }
        catch {
            $entraCode = if ($_.ErrorDetails.Message -match '\bAADSTS[0-9]+\b') { $Matches[0] } else { $null }
            $message = if ($entraCode) { "Microsoft Entra nevydala token ($entraCode)." } else { 'Požadavek na token Microsoft Entra selhal.' }
            $result = [pscustomobject]@{
                Status = $message
                Retry = $entraCode -in 'AADSTS700016', 'AADSTS65001', 'AADSTS501051'
            }
        }
        if (-not $result.Retry) { return $result.Status }
        if ($attempt -eq $retryDelays.Count) {
            return "$($result.Status) Ověření zatím neprošlo. Po propsání oprávnění zkuste Test v MyÚčtu se stejným Client ID a Client Secretem."
        }
        $delay = $retryDelays[$attempt]
        Write-Host "$($result.Status) Za $delay sekund zkusím připojení znovu."
        Start-Sleep -Seconds $delay
    }
}

function Grant-MyUctoDelegatedImap([string]$PrincipalId, [string]$GraphResourceId, [string]$Scope) {
    $grants = @(Get-MgOauth2PermissionGrant -Filter "clientId eq '$PrincipalId'" -All | Where-Object {
        $_.ResourceId -eq $GraphResourceId -and $_.ConsentType -eq 'AllPrincipals'
    })
    if ($grants.Count -gt 1) {
        throw "Entra vrátila více souhlasů pro Microsoft Graph a všechny uživatele. Ověřte souhlasy podnikové aplikace v Entra."
    }
    if ($grants.Count -eq 0) {
        $grant = New-MgOauth2PermissionGrant -BodyParameter @{
            ClientId = $PrincipalId
            ResourceId = $GraphResourceId
            ConsentType = 'AllPrincipals'
            Scope = $Scope
        }
        if ($grant.ClientId -ne $PrincipalId -or $grant.ResourceId -ne $GraphResourceId -or
            $grant.ConsentType -ne 'AllPrincipals' -or ($grant.Scope -split '\s+') -cnotcontains $Scope) {
            throw "Microsoft Graph nepotvrdil udělení $Scope. Počkejte na propsání a skript spusťte znovu."
        }
    }
    else {
        $currentScopes = @($grants[0].Scope -split '\s+' | Where-Object { $_ })
        if ($currentScopes -cnotcontains $Scope) {
            Update-MgOauth2PermissionGrant -OAuth2PermissionGrantId $grants[0].Id -BodyParameter @{
                Scope = ($currentScopes + @($Scope)) -join ' '
            } | Out-Null
        }
    }
    Write-Host "Entra potvrdila souhlas pro delegované oprávnění $Scope pro všechny uživatele tenantu."
}

function Initialize-MyUctoApp([string]$Mailbox, [bool]$IncludeDelegatedImap) {
    $exchangeAppId = '00000002-0000-0ff1-ce00-000000000000'
    $resources = @(Get-MgServicePrincipal -Filter "appId eq '$exchangeAppId'" -Property Id, AppId, AppRoles)
    if ($resources.Count -ne 1 -or -not $resources[0].Id) {
        throw 'V připojeném tenantu se nepodařilo najít službu Office 365 Exchange Online.'
    }
    $exchange = $resources[0]
    $roles = @($exchange.AppRoles | Where-Object {
        $_.Value -eq 'IMAP.AccessAsApp' -and $_.IsEnabled -and $_.AllowedMemberTypes -contains 'Application'
    })
    if ($roles.Count -ne 1 -or -not $roles[0].Id) {
        throw 'Exchange Online v tomto tenantu nenabízí aplikační oprávnění IMAP.AccessAsApp.'
    }
    $imapRoleId = $roles[0].Id
    $desired = [ordered]@{}
    $desired[$exchangeAppId] = @{ Id = $imapRoleId; Type = 'Role'; Name = 'IMAP.AccessAsApp' }
    if ($IncludeDelegatedImap) {
        $graphAppId = '00000003-0000-0000-c000-000000000000'
        $graphResources = @(Get-MgServicePrincipal -Filter "appId eq '$graphAppId'" -Property Id, AppId, Oauth2PermissionScopes)
        if ($graphResources.Count -ne 1 -or -not $graphResources[0].Id) {
            throw 'V připojeném tenantu se nepodařilo najít službu Microsoft Graph.'
        }
        $graph = $graphResources[0]
        $delegatedScope = 'IMAP.AccessAsUser.All'
        $scopes = @($graph.Oauth2PermissionScopes | Where-Object { $_.Value -ceq $delegatedScope -and $_.IsEnabled })
        if ($scopes.Count -ne 1 -or -not $scopes[0].Id) {
            throw "Microsoft Graph v tomto tenantu nenabízí delegované oprávnění $delegatedScope."
        }
        $desired[$graphAppId] = @{ Id = $scopes[0].Id; Type = 'Scope'; Name = $delegatedScope }
    }

    $name = "MyÚčto IMAP - $Mailbox"
    $name = $name.Substring(0, [Math]::Min(256, $name.Length))
    $escapedName = $name.Replace("'", "''")
    $description = "MyÚčto SMTP mailbox: $Mailbox"
    $apps = @(Get-MgApplication -Filter "displayName eq '$escapedName'" -Property Id, AppId, Description, SignInAudience, RequiredResourceAccess -All)
    if ($apps.Count -eq 0) {
        $app = New-MgApplication -BodyParameter @{
            DisplayName = $name
            Description = $description
            SignInAudience = 'AzureADMyOrg'
            RequiredResourceAccess = @(foreach ($resource in $desired.GetEnumerator()) {
                @{ ResourceAppId = $resource.Key; ResourceAccess = @(@{ Id = $resource.Value.Id; Type = $resource.Value.Type }) }
            })
        }
        Write-Host "Vytvořena registrace aplikace '$name'."
    }
    else {
        if ($apps.Count -ne 1 -or $apps[0].Description -ne $description -or $apps[0].SignInAudience -ne 'AzureADMyOrg') {
            throw "Název '$name' už používá jiná nebo nejednoznačná registrace aplikace. Ověřte ji v Entra."
        }
        $app = $apps[0]
        $requested = [ordered]@{}
        foreach ($resource in $app.RequiredResourceAccess) {
            $requested[$resource.ResourceAppId] = @(foreach ($permission in $resource.ResourceAccess) {
                if ($permission.Type -eq 'Role' -and ($resource.ResourceAppId -ne $exchangeAppId -or $permission.Id -ne $imapRoleId)) {
                    throw "Registrace '$name' požaduje další aplikační oprávnění. Ověřte je v Entra."
                }
                @{ Id = $permission.Id; Type = $permission.Type }
            })
        }
        $added = @(foreach ($resource in $desired.GetEnumerator()) {
            $permission = $resource.Value
            $current = @($requested[$resource.Key] | Where-Object { $_ })
            if (-not ($current | Where-Object { $_.Id -eq $permission.Id -and $_.Type -eq $permission.Type })) {
                $requested[$resource.Key] = $current + @(@{ Id = $permission.Id; Type = $permission.Type })
                $permission.Name
            }
        })
        if ($added.Count -gt 0) {
            $updated = @(foreach ($resource in $requested.GetEnumerator()) {
                @{ ResourceAppId = $resource.Key; ResourceAccess = $resource.Value }
            })
            Update-MgApplication -ApplicationId $app.Id -BodyParameter @{ RequiredResourceAccess = $updated } | Out-Null
            Write-Host "Do registrace aplikace bylo doplněno $($added -join ', ')."
        }
        Write-Host "Používám existující registraci aplikace '$name'."
    }
    if (-not $app.AppId -or -not $app.Id) { throw 'Entra nevrátila identifikátory registrace aplikace.' }

    $principals = @(Get-MgServicePrincipal -Filter "appId eq '$($app.AppId)'" -Property Id, AppId)
    if ($principals.Count -eq 0) {
        $principal = New-MgServicePrincipal -BodyParameter @{ AppId = $app.AppId }
    }
    elseif ($principals.Count -eq 1) { $principal = $principals[0] }
    else { throw 'Entra vrátila více podnikových aplikací pro stejné Client ID.' }
    if (-not $principal.Id -or $principal.AppId -ne $app.AppId) {
        throw 'Není možné ověřit identifikátory podnikové aplikace v Entra.'
    }

    $assignments = @(Get-MgServicePrincipalAppRoleAssignment -ServicePrincipalId $principal.Id -All)
    if ($assignments | Where-Object { $_.ResourceId -ne $exchange.Id -or $_.AppRoleId -ne $imapRoleId }) {
        throw "Podniková aplikace '$name' má přidělená další aplikační oprávnění. Ověřte je v Entra."
    }
    if ($assignments.Count -eq 0) {
        $grant = New-MgServicePrincipalAppRoleAssignedTo -ServicePrincipalId $exchange.Id -BodyParameter @{
            PrincipalId = $principal.Id
            ResourceId = $exchange.Id
            AppRoleId = $imapRoleId
        }
        if ($grant.PrincipalId -ne $principal.Id -or $grant.ResourceId -ne $exchange.Id -or $grant.AppRoleId -ne $imapRoleId) {
            throw 'Microsoft Graph nepotvrdil udělení IMAP.AccessAsApp. Počkejte na propsání a skript spusťte znovu.'
        }
    }
    Write-Host 'Entra potvrdila aplikační oprávnění IMAP.AccessAsApp.'
    if ($IncludeDelegatedImap) {
        Grant-MyUctoDelegatedImap $principal.Id $graph.Id $delegatedScope
    }
    return [pscustomobject]@{
        ApplicationObjectId = $app.Id
        ClientId = [guid]$app.AppId
        EnterpriseObjectId = [guid]$principal.Id
    }
}

function Get-ExchangeApp([guid]$ApplicationClientId, [guid]$EnterpriseObjectId) {
    Get-ServicePrincipal | Where-Object {
        $_.AppId -eq $ApplicationClientId -or $_.ObjectId -eq $EnterpriseObjectId
    }
}

function Get-AppFullAccess([string]$Mailbox, [string]$ExchangeIdentity) {
    Get-MailboxPermission -Identity $Mailbox -User $ExchangeIdentity |
        Where-Object { $_.AccessRights -contains 'FullAccess' }
}

function Set-MyUctoMailbox([guid]$ExpectedTenantId, [guid]$ApplicationClientId, [guid]$EnterpriseObjectId, [string]$Mailbox) {
    Import-RequiredModule 'ExchangeOnlineManagement' '3.2'
    if (@(Get-ConnectionInformation).Count -ne 0) {
        throw 'Spusťte skript v novém okně PowerShellu bez připojení k Exchange.'
    }

    try {
        Write-Host 'Přihlaste se účtem správce Exchange Online z organizace, ve které je cílová schránka.'
        Connect-ExchangeOnline -ShowBanner:$false | Out-Host
        $connections = @(Get-ConnectionInformation)
        if ($connections.Count -ne 1 -or $connections[0].State -ne 'Connected' -or
            $connections[0].TenantID -ne $ExpectedTenantId) {
            throw 'Připojení k Exchange Online neodpovídá tenantu z přihlášení do Microsoft Graph. Spusťte skript znovu a v obou přihlášeních vyberte stejnou organizaci.'
        }

        $mailboxes = @(Get-EXOMailbox -PrimarySmtpAddress $mailbox)
        if ($mailboxes.Count -ne 1 -or [string]$mailboxes[0].PrimarySmtpAddress -ne $mailbox -or
            $mailboxes[0].RecipientTypeDetails -notin @('UserMailbox', 'SharedMailbox')) {
            throw 'V připojeném tenantu se nenašla jedna běžná nebo sdílená schránka s touto primární SMTP adresou.'
        }
        $primarySmtp = [string]$mailboxes[0].PrimarySmtpAddress

        $imapEnabled = (Get-CASMailbox -Identity $primarySmtp).ImapEnabled
        if ($imapEnabled -ne $true) {
            if ($imapEnabled -ne $false) { throw 'Exchange nevrátil stav IMAP. Ověřte ho u schránky v Exchange.' }
            if (-not (Read-YesNo "IMAP je pro $primarySmtp vypnutý. Povolit ho pro tuto schránku?")) {
                throw 'IMAP je pro tuto schránku vypnutý.'
            }
        }

        $apps = @(Get-ExchangeApp $ApplicationClientId $EnterpriseObjectId)
        if ($apps.Count -eq 0) {
            New-ServicePrincipal -AppId $ApplicationClientId -ObjectId $EnterpriseObjectId -DisplayName 'MyÚčto IMAP' | Out-Null
            $apps = @(Get-ExchangeApp $ApplicationClientId $EnterpriseObjectId)
        }
        if ($apps.Count -ne 1 -or $apps[0].AppId -ne $ApplicationClientId -or
            $apps[0].ObjectId -ne $EnterpriseObjectId -or -not $apps[0].Identity) {
            throw 'V Exchange se nepodařilo ověřit jediný Service Principal odpovídající oběma ID.'
        }
        $exchangeIdentity = $apps[0].Identity
        $fullAccess = @(Get-AppFullAccess $primarySmtp $exchangeIdentity)
        if ($fullAccess | Where-Object { $_.Deny -eq $true }) {
            throw 'Pro tuto identitu existuje zákaz FullAccess. Správce musí ověřit jeho původ.'
        }

        if ($imapEnabled -eq $false) {
            Set-CASMailbox -Identity $primarySmtp -ImapEnabled $true | Out-Null
            if ((Get-CASMailbox -Identity $primarySmtp).ImapEnabled -ne $true) {
                throw 'Exchange zatím nepotvrdil zapnutí IMAP. Ověřte stav a skript spusťte znovu.'
            }
        }
        if (-not ($fullAccess | Where-Object { $_.Deny -eq $false -and $_.IsInherited -eq $false })) {
            Add-MailboxPermission -Identity $primarySmtp -User $exchangeIdentity -AccessRights FullAccess -InheritanceType All | Out-Null
            $fullAccess = @(Get-AppFullAccess $primarySmtp $exchangeIdentity)
        }
        if (($fullAccess | Where-Object { $_.Deny -eq $true }) -or
            -not ($fullAccess | Where-Object { $_.Deny -eq $false -and $_.IsInherited -eq $false })) {
            throw 'Exchange zatím nepotvrdil přímé povolení FullAccess. Ověřte stav a skript spusťte znovu.'
        }
        Write-Host "Exchange potvrdil IMAP a přímé FullAccess pro schránku $primarySmtp."
    }
    finally {
        Disconnect-ExchangeOnline -Confirm:$false -ErrorAction SilentlyContinue | Out-Null
    }
}

if ($ExchangeOnly) {
    if (-not $TenantId -or $TenantId -eq [guid]::Empty -or -not $ClientId -or $ClientId -eq [guid]::Empty -or
        -not $EnterpriseObjectId -or $EnterpriseObjectId -eq [guid]::Empty -or [string]::IsNullOrWhiteSpace($MailboxAddress)) {
        throw 'Spusťte skript bez argumentů. Údaje z Entra si načte automaticky.'
    }
    Set-MyUctoMailbox $TenantId $ClientId $EnterpriseObjectId $MailboxAddress
    return
}

Write-Host 'MyÚčto | Nastavení a ověření schránky Microsoft 365'
$MailboxAddress = Read-MailboxAddress
$includeDelegatedImap = Read-YesNo 'Přidat také IMAP.AccessAsUser.All v Microsoft Graph a udělit k němu souhlas pro celý tenant?'
Import-RequiredModule 'Microsoft.Graph.Applications' '2.0'
$graphScopes = @('Application.ReadWrite.All', 'Application.Read.All', 'AppRoleAssignment.ReadWrite.All')
if ($includeDelegatedImap) {
    Import-RequiredModule 'Microsoft.Graph.Identity.SignIns' '2.0'
    $graphScopes += 'DelegatedPermissionGrant.ReadWrite.All'
}

try {
    Write-Host 'Přihlaste se účtem správce Entra ze stejné organizace jako schránka. Pokud Microsoft vyžádá souhlas pro správu aplikací, potvrďte ho.'
    Connect-MgGraph -Scopes $graphScopes -ContextScope Process -NoWelcome | Out-Host
    $TenantId = [guid]::Empty
    if (-not [guid]::TryParse([string](Get-MgContext).TenantId, [ref]$TenantId) -or $TenantId -eq [guid]::Empty) {
        throw 'Z přihlášení k Microsoft Graph se nepodařilo zjistit Tenant ID.'
    }
    Write-Host ('Připojený tenant        {0}' -f $TenantId)
    $settings = Initialize-MyUctoApp $MailboxAddress $includeDelegatedImap

    if ($PSVersionTable.PSEdition -eq 'Desktop') {
        $executable = Join-Path $PSHOME 'powershell.exe'
    }
    elseif ([IO.Path]::DirectorySeparatorChar -eq '\') {
        $executable = Join-Path $PSHOME 'pwsh.exe'
    }
    else {
        $executable = Join-Path $PSHOME 'pwsh'
    }
    $PSNativeCommandUseErrorActionPreference = $false
    & $executable -NoLogo -NoProfile -File $PSCommandPath -ExchangeOnly -TenantId $TenantId -ClientId $settings.ClientId -EnterpriseObjectId $settings.EnterpriseObjectId -MailboxAddress $MailboxAddress
    if ($LASTEXITCODE -ne 0) {
        throw 'Nastavení Exchange se nezdařilo. Po vyřešení uvedené chyby spusťte skript se stejnou adresou schránky.'
    }

    $secret = $null
    $verification = 'Přihlášení nebylo ověřeno. V MyÚčtu použijte Test s klíčem pro zobrazený Client ID.'
    if (Read-YesNo 'Vytvořit nový Client Secret v Entra s nejdelší povolenou platností (až 24 měsíců) a zobrazit ho v závěrečné tabulce?') {
        Write-Host 'Hodnotu klíče zobrazujte v soukromé konzoli bez záznamu relace.'
        try {
            $credential = New-MyUctoSecret $settings.ApplicationObjectId
            if ($credential) {
                $secret = $credential.SecretText
                Write-Host ('Platnost nového Client Secretu do {0:u}.' -f $credential.EndDateTime)
            }
        }
        catch {
            Write-Warning "Client Secret se nepodařilo vytvořit. Zkontrolujte klíče aplikace v Entra. $($_.Exception.Message)"
        }
    }
    if ($secret) {
        Write-Host 'Ověřuji vydání aplikačního tokenu a připojení k Exchange přes TLS.'
        $verification = Test-MyUctoConnection $TenantId $settings.ClientId $MailboxAddress $secret
    }
    Show-MyUctoSettings $TenantId $settings.ClientId $MailboxAddress $secret $verification
}
finally {
    Disconnect-MgGraph -ErrorAction SilentlyContinue | Out-Null
}
