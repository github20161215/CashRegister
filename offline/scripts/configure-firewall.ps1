<#
.SYNOPSIS
Create or update the Windows Firewall inbound rule for the offline web port.

The rule opens one TCP port (8081 by default) and scopes RemoteAddress to
LocalSubnet on Domain, Private and Public profiles. Keeping the Public profile
means a store PC whose Windows network is classified as Public still serves
phones on the same Wi-Fi/LAN, while LocalSubnet prevents internet exposure.
The script never disables the firewall. Repeated runs update the same rule
instead of adding duplicates.

Exit 0 prints FIREWALL_OK <json>. Exit 1 prints FIREWALL_FAIL <reason>.
-DryRun validates the request and prints the desired rule without touching the
firewall (used by offline/scripts/test-firewall-rule.ps1).
#>
param(
    [int]$Port = 8081,
    [string]$RuleName = "",
    [ValidateSet("Domain", "Private", "Public")][string[]]$SimulateNetworkProfile = @(),
    [switch]$DryRun,
    [switch]$Remove,
    [switch]$Json
)

$ErrorActionPreference = "Stop"

function Emit([string]$Prefix, [hashtable]$Data) {
    Write-Output ($Prefix + " " + ($Data | ConvertTo-Json -Compress -Depth 8))
}

try {
    if ($Port -lt 1 -or $Port -gt 65535) { throw "invalid TCP port: $Port" }
    if ($RuleName -eq "") { $RuleName = "Lishoufu HTTP $Port" }
    if ($RuleName.Length -gt 120) { throw "firewall rule name is too long" }

    $desired = [ordered]@{
        name = $RuleName
        enabled = $true
        direction = "Inbound"
        action = "Allow"
        protocol = "TCP"
        localPort = $Port
        remoteAddress = "LocalSubnet"
        profiles = @("Domain", "Private", "Public")
        description = "Lishoufu offline business web port (TCP 8081; LocalSubnet only; no internet exposure)"
    }

    $netProfiles = if ($SimulateNetworkProfile.Count -gt 0) {
        @($SimulateNetworkProfile)
    } else {
        @(Get-NetConnectionProfile -ErrorAction SilentlyContinue |
            Select-Object -ExpandProperty NetworkCategory -Unique)
    }
    $publicOnly = $netProfiles.Count -gt 0 -and
        (@($netProfiles | Where-Object { $_ -ne "Public" }).Count -eq 0)

    if ($DryRun) {
        Emit "FIREWALL_OK" @{
            ok = $true; dryRun = $true; rule = $desired
            networkProfiles = $netProfiles; publicOnly = $publicOnly
        }
        exit 0
    }

    $cmdlets = @("Get-NetFirewallRule", "New-NetFirewallRule", "Remove-NetFirewallRule")
    foreach ($cmdlet in $cmdlets) {
        if (-not (Get-Command $cmdlet -ErrorAction SilentlyContinue)) {
            throw "Windows Firewall cmdlet unavailable: $cmdlet"
        }
    }

    $existing = @(Get-NetFirewallRule -DisplayName $RuleName -ErrorAction SilentlyContinue)
    if ($Remove) {
        foreach ($rule in $existing) { Remove-NetFirewallRule -Name $rule.Name -ErrorAction Stop }
        Emit "FIREWALL_OK" @{ ok = $true; removed = $existing.Count; rule = $desired }
        exit 0
    }

    # Remove before create so repeated installs never accumulate duplicate rules
    # and a changed port/profile always takes effect. All three profiles are
    # covered, but LocalSubnet keeps the listener off the internet even when
    # Windows classifies the shop Wi-Fi as Public.
    foreach ($rule in $existing) { Remove-NetFirewallRule -Name $rule.Name -ErrorAction Stop }
    $created = New-NetFirewallRule `
        -DisplayName $RuleName `
        -Description $desired.description `
        -Direction Inbound `
        -Action Allow `
        -Protocol TCP `
        -LocalPort $Port `
        -RemoteAddress LocalSubnet `
        -Profile Domain,Private,Public `
        -Enabled True `
        -ErrorAction Stop

    # Verify the effective filter, not just that a rule with the name exists.
    $rules = @(Get-NetFirewallRule -DisplayName $RuleName -ErrorAction Stop)
    if ($rules.Count -ne 1) { throw "expected exactly one firewall rule, found $($rules.Count)" }
    $rule = $rules[0]
    $portFilter = $rule | Get-NetFirewallPortFilter
    $addressFilter = $rule | Get-NetFirewallAddressFilter
    $profiles = @($rule.Profile.ToString().Split(',') | ForEach-Object { $_.Trim() })
    $remote = @($addressFilter.RemoteAddress | ForEach-Object { [string]$_ })
    $enabled = [string]$rule.Enabled

    $ok = $enabled -eq "True" -and $rule.Direction -eq "Inbound" -and $rule.Action -eq "Allow" `
        -and ([string]$portFilter.Protocol).ToUpperInvariant() -eq "TCP" `
        -and ((@($portFilter.LocalPort) | ForEach-Object { [string]$_ }) -contains [string]$Port) `
        -and ($remote -contains "LocalSubnet") `
        -and ($profiles -contains "Domain") -and ($profiles -contains "Private") `
        -and ($profiles -contains "Public")
    if (-not $ok) {
        throw ("firewall rule verification failed: enabled=$enabled direction=$($rule.Direction) action=$($rule.Action) " +
            "protocol=$($portFilter.Protocol) port=$(@($portFilter.LocalPort) -join ',') remote=$($remote -join ',') profiles=$($profiles -join ',')")
    }

    Emit "FIREWALL_OK" @{
        ok = $true
        rule = $desired
        ruleId = [string]$created.Name
        networkProfiles = $netProfiles
        publicOnly = $publicOnly
        warning = $(if ($publicOnly) { "current network is Public; the TCP 8081 rule still applies to LocalSubnet, internet exposure stays blocked" } else { $null })
    }
    exit 0
} catch {
    Emit "FIREWALL_FAIL" @{ ok = $false; error = $_.Exception.Message; ruleName = $RuleName; port = $Port }
    exit 1
}
