[CmdletBinding()]
param(
    [string]$EnvFile = 'docker/.env.demo'
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$OutputEncoding = New-Object System.Text.UTF8Encoding($false)

$ProjectName = 'stockflow-demo'
$RepoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$EnvPath = Join-Path $RepoRoot $EnvFile
$ComposeBase = Join-Path $RepoRoot 'docker-compose.yml'
$ComposeLocal = Join-Path $RepoRoot 'docker-compose.local.yml'

function New-DemoPassword {
    param([int]$Length = 20)
    $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ'
    $lower = 'abcdefghijkmnopqrstuvwxyz'
    $digits = '23456789'
    $symbols = '!@#%^*_-'
    $all = $upper + $lower + $digits + $symbols
    $bytes = New-Object byte[] ($Length + 4)
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        $rng.GetBytes($bytes)
    } finally {
        $rng.Dispose()
    }
    $chars = New-Object System.Collections.Generic.List[char]
    $chars.Add($upper[$bytes[0] % $upper.Length])
    $chars.Add($lower[$bytes[1] % $lower.Length])
    $chars.Add($digits[$bytes[2] % $digits.Length])
    $chars.Add($symbols[$bytes[3] % $symbols.Length])
    for ($i = 4; $i -lt $Length; $i++) {
        $chars.Add($all[$bytes[$i] % $all.Length])
    }
    # Fisher-Yates shuffle
    for ($i = $chars.Count - 1; $i -gt 0; $i--) {
        $j = $bytes[$i] % ($i + 1)
        $tmp = $chars[$i]
        $chars[$i] = $chars[$j]
        $chars[$j] = $tmp
    }
    return (-join $chars)
}

function Get-EnvValue {
    param([string]$Path, [string]$Key, [string]$Default = '')
    $line = Get-Content -Path $Path | Where-Object { $_ -match "^\s*$([regex]::Escape($Key))=" } | Select-Object -Last 1
    if (-not $line) { return $Default }
    return (($line -split '=', 2)[1].Trim().Trim('"').Trim("'"))
}

function Get-CurrentUserSidString {
    $sid = [System.Security.Principal.WindowsIdentity]::GetCurrent().User.Value
    if ([string]::IsNullOrWhiteSpace($sid) -or $sid -notmatch '^S-1-') {
        throw 'Unable to resolve a valid Windows Security Identifier (SID) for the current user.'
    }
    return $sid
}

function Assert-PrivateDirectoryAcl {
    param([Parameter(Mandatory = $true)][string]$DirectoryPath)

    if (-not (Test-Path -LiteralPath $DirectoryPath -PathType Container)) {
        throw "ACL verification failed: directory '$DirectoryPath' does not exist."
    }

    $currentSid = Get-CurrentUserSidString
    $acl = Get-Acl -LiteralPath $DirectoryPath
    if (-not $acl.AreAccessRulesProtected) {
        throw "ACL verification failed for directory '$DirectoryPath': inherited permissions remain enabled."
    }

    $rules = @($acl.Access)
    if ($rules.Count -eq 0) {
        throw "ACL verification failed for directory '$DirectoryPath': no access rules found."
    }

    $requiredRights = (
        [System.Security.AccessControl.FileSystemRights]::Read -bor
        [System.Security.AccessControl.FileSystemRights]::Write -bor
        [System.Security.AccessControl.FileSystemRights]::ListDirectory -bor
        [System.Security.AccessControl.FileSystemRights]::CreateFiles
    )
    $hasRequiredUserAllow = $false

    foreach ($rule in $rules) {
        if ($rule.IsInherited) {
            throw "ACL verification failed for directory '$DirectoryPath': unexpected inherited access rule detected."
        }
        $ruleSid = $rule.IdentityReference.Translate([System.Security.Principal.SecurityIdentifier]).Value
        if ($ruleSid -ne $currentSid) {
            throw "ACL verification failed for directory '$DirectoryPath': unauthorized principal SID '$ruleSid' present."
        }
        if ($rule.AccessControlType -ne [System.Security.AccessControl.AccessControlType]::Allow) {
            throw "ACL verification failed for directory '$DirectoryPath': unexpected non-Allow access rule detected."
        }
        if (($rule.FileSystemRights -band $requiredRights) -eq $requiredRights) {
            $hasRequiredUserAllow = $true
        }
    }

    if (-not $hasRequiredUserAllow) {
        throw "ACL verification failed for directory '$DirectoryPath': current user does not hold required directory Allow permissions."
    }
}

function Assert-PrivateFileAcl {
    param([Parameter(Mandatory = $true)][string]$FilePath)

    if (-not (Test-Path -LiteralPath $FilePath -PathType Leaf)) {
        throw "ACL verification failed: file '$FilePath' does not exist."
    }

    $currentSid = Get-CurrentUserSidString
    $acl = Get-Acl -LiteralPath $FilePath
    if (-not $acl.AreAccessRulesProtected) {
        throw "ACL verification failed for file '$FilePath': inherited permissions remain enabled."
    }

    $rules = @($acl.Access)
    if ($rules.Count -eq 0) {
        throw "ACL verification failed for file '$FilePath': no access rules found."
    }

    $hasRequiredUserAllow = $false
    foreach ($rule in $rules) {
        if ($rule.IsInherited) {
            throw "ACL verification failed for file '$FilePath': unexpected inherited access rule detected."
        }
        $ruleSid = $rule.IdentityReference.Translate([System.Security.Principal.SecurityIdentifier]).Value
        if ($ruleSid -ne $currentSid) {
            throw "ACL verification failed for file '$FilePath': unauthorized principal SID '$ruleSid' present."
        }
        if ($rule.AccessControlType -ne [System.Security.AccessControl.AccessControlType]::Allow) {
            throw "ACL verification failed for file '$FilePath': unexpected non-Allow access rule detected."
        }
        $hasRead = (($rule.FileSystemRights -band [System.Security.AccessControl.FileSystemRights]::Read) -eq [System.Security.AccessControl.FileSystemRights]::Read)
        $hasWrite = (($rule.FileSystemRights -band [System.Security.AccessControl.FileSystemRights]::Write) -eq [System.Security.AccessControl.FileSystemRights]::Write)
        if ($hasRead -and $hasWrite) {
            $hasRequiredUserAllow = $true
        }
    }

    if (-not $hasRequiredUserAllow) {
        throw "ACL verification failed for file '$FilePath': current user does not hold required Read/Write Allow access."
    }
}

function Initialize-PrivateCredentialDirectory {
    param([Parameter(Mandatory = $true)][string]$DirectoryPath)

    $currentSid = Get-CurrentUserSidString
    $sidObj = New-Object System.Security.Principal.SecurityIdentifier($currentSid)

    $dirSecurity = New-Object System.Security.AccessControl.DirectorySecurity
    $dirSecurity.SetAccessRuleProtection($true, $false)
    $accessRule = New-Object System.Security.AccessControl.FileSystemAccessRule(
        $sidObj,
        [System.Security.AccessControl.FileSystemRights]::FullControl,
        ([System.Security.AccessControl.InheritanceFlags]::ContainerInherit -bor [System.Security.AccessControl.InheritanceFlags]::ObjectInherit),
        [System.Security.AccessControl.PropagationFlags]::None,
        [System.Security.AccessControl.AccessControlType]::Allow
    )
    $dirSecurity.AddAccessRule($accessRule)

    if (-not (Test-Path -LiteralPath $DirectoryPath -PathType Container)) {
        $null = [System.IO.Directory]::CreateDirectory($DirectoryPath, $dirSecurity)
    } else {
        [System.IO.Directory]::SetAccessControl($DirectoryPath, $dirSecurity)
    }

    $grantTarget = "*$currentSid"
    $null = & icacls $DirectoryPath /inheritance:r /grant:r "${grantTarget}:(OI)(CI)(F)" 2>&1
    if ($LASTEXITCODE -ne 0) {
        throw "Failed to apply restricted ACL on credential directory '$DirectoryPath' (icacls exit $LASTEXITCODE)."
    }

    Assert-PrivateDirectoryAcl -DirectoryPath $DirectoryPath
}

function Initialize-PrivateCredentialFile {
    param([Parameter(Mandatory = $true)][string]$FilePath)

    $parentDir = Split-Path -Path $FilePath -Parent
    Assert-PrivateDirectoryAcl -DirectoryPath $parentDir

    $currentSid = Get-CurrentUserSidString
    $sidObj = New-Object System.Security.Principal.SecurityIdentifier($currentSid)

    $fileSecurity = New-Object System.Security.AccessControl.FileSecurity
    $fileSecurity.SetAccessRuleProtection($true, $false)
    $fileRule = New-Object System.Security.AccessControl.FileSystemAccessRule(
        $sidObj,
        ([System.Security.AccessControl.FileSystemRights]::Read -bor [System.Security.AccessControl.FileSystemRights]::Write),
        [System.Security.AccessControl.AccessControlType]::Allow
    )
    $fileSecurity.AddAccessRule($fileRule)

    if (-not (Test-Path -LiteralPath $FilePath -PathType Leaf)) {
        # Create empty 0-byte file inside the already-restricted directory before writing any secrets
        [System.IO.File]::WriteAllBytes($FilePath, [byte[]]@())
    }
    [System.IO.File]::SetAccessControl($FilePath, $fileSecurity)

    $grantTarget = "*$currentSid"
    $null = & icacls $FilePath /inheritance:r /grant:r "${grantTarget}:(R,W)" 2>&1
    if ($LASTEXITCODE -ne 0) {
        throw "Failed to apply restricted ACL on credential file '$FilePath' (icacls exit $LASTEXITCODE)."
    }

    Assert-PrivateFileAcl -FilePath $FilePath
}

function Write-PrivateCredentialFile {
    param(
        [Parameter(Mandatory = $true)][string]$DirectoryPath,
        [Parameter(Mandatory = $true)][string]$FilePath,
        [Parameter(Mandatory = $true)][string]$Content
    )

    Initialize-PrivateCredentialDirectory -DirectoryPath $DirectoryPath
    Initialize-PrivateCredentialFile -FilePath $FilePath

    # Write sensitive contents only after both directory and file ACLs are verified
    [System.IO.File]::WriteAllText($FilePath, $Content, (New-Object System.Text.UTF8Encoding($false)))

    Assert-PrivateFileAcl -FilePath $FilePath
}

function Read-ExistingDemoCredentials {
    param(
        [Parameter(Mandatory = $true)][string]$FilePath,
        [string]$DirectoryPath = ''
    )

    if ([string]::IsNullOrWhiteSpace($DirectoryPath)) {
        $DirectoryPath = Split-Path -Path $FilePath -Parent
    }

    # Refuse to read credentials unless both directory and file ACLs are verified
    Assert-PrivateDirectoryAcl -DirectoryPath $DirectoryPath
    Assert-PrivateFileAcl -FilePath $FilePath

    $map = @{}
    $lines = Get-Content -LiteralPath $FilePath -ErrorAction Stop
    foreach ($line in $lines) {
        if ($line -match '^\[[^\]]+\]\s+([^\s|]+)\s*\|\s*(.+)$') {
            $email = $Matches[1].Trim()
            $password = $Matches[2].Trim()
            if (-not [string]::IsNullOrWhiteSpace($email) -and -not [string]::IsNullOrWhiteSpace($password)) {
                $map[$email] = $password
            }
        }
    }
    return $map
}

function Open-ProtectedDemoCredentials {
    param(
        [Parameter(Mandatory = $true)][string]$DirectoryPath,
        [Parameter(Mandatory = $true)][string]$FilePath
    )

    $existedBefore = Test-Path -LiteralPath $FilePath -PathType Leaf

    # 1. Protect and verify directory ACL before accessing the credential file
    Initialize-PrivateCredentialDirectory -DirectoryPath $DirectoryPath

    # 2. Protect and verify file ACL before reading (preserves existing contents if present)
    Initialize-PrivateCredentialFile -FilePath $FilePath

    # 3. Only read credentials after both directory and file ACLs are protected and verified
    $creds = Read-ExistingDemoCredentials -DirectoryPath $DirectoryPath -FilePath $FilePath

    return [pscustomobject]@{
        FileExisted = $existedBefore
        Credentials = $creds
    }
}

function Test-DemoSeedCompleteness {
    param([Parameter(Mandatory = $true)][psobject]$SeedState)

    $missing = New-Object System.Collections.Generic.List[string]
    $invalid = New-Object System.Collections.Generic.List[string]
    $unrepairable = New-Object System.Collections.Generic.List[string]

    # 1. Accounts (6 required: exact single role assignment + expected account_country)
    $expectedAccountRoles = [ordered]@{
        admin       = 'Admin'
        manager     = 'Manager'
        staff       = 'Staff'
        viewer      = 'Viewer'
        customer_my = 'Customer'
        customer_sg = 'Customer'
    }
    foreach ($acctEntry in $expectedAccountRoles.GetEnumerator()) {
        $acctKey = $acctEntry.Key
        $expectedRole = $acctEntry.Value
        $acctObj = $null
        if ($null -ne $SeedState.PSObject.Properties['accounts'] -and $null -ne $SeedState.accounts -and $SeedState.accounts.PSObject.Properties[$acctKey]) {
            $acctObj = $SeedState.accounts.$acctKey
        }
        if ($null -eq $acctObj -or -not [bool]$acctObj.exists) {
            $missing.Add("account:$acctKey")
            continue
        }

        $actualRoles = @()
        if ($null -ne $acctObj.PSObject.Properties['roles'] -and $null -ne $acctObj.roles) {
            $actualRoles = @($acctObj.roles | ForEach-Object { [string]$_ })
        }

        if (@($actualRoles).Count -eq 0) {
            $msg = "account:${acctKey}:missing_role(expected=${expectedRole},actual=none)"
            $invalid.Add($msg)
            if ($acctKey -in @('admin', 'customer_my', 'customer_sg')) {
                $unrepairable.Add($msg)
            }
        } elseif (@($actualRoles).Count -ne 1 -or $actualRoles[0] -cne $expectedRole) {
            $actualRolesText = $actualRoles -join ','
            $msg = "account:${acctKey}:invalid_roles(expected=${expectedRole},actual=${actualRolesText})"
            $invalid.Add($msg)
            # Never silently remove additional or unexpected roles from an existing account
            $unrepairable.Add($msg)
        }

        $countryOk = ($null -ne $acctObj.PSObject.Properties['country_ok'] -and [bool]$acctObj.country_ok)
        if (-not $countryOk) {
            $msg = "account:${acctKey}:invalid_country"
            $invalid.Add($msg)
            $unrepairable.Add($msg)
        }
    }

    # 2. Categories (3 required, active)
    $requiredCategories = @('Smart Electronics', 'Workspace Essentials', 'Storage & Networking')
    $catMap = $null
    if ($null -ne $SeedState.PSObject.Properties['categories']) { $catMap = $SeedState.categories }
    foreach ($catName in $requiredCategories) {
        $catObj = $null
        if ($null -ne $catMap -and $catMap.PSObject.Properties[$catName]) {
            $catObj = $catMap.$catName
        }
        if ($null -eq $catObj -or -not [bool]$catObj.exists) {
            $missing.Add("category:$catName")
        } elseif ($null -ne $catObj.PSObject.Properties['is_active'] -and -not [bool]$catObj.is_active) {
            $msg = "category:${catName}:inactive"
            $invalid.Add($msg)
            $unrepairable.Add($msg)
        }
    }

    # 3. Products (6 required SKUs, active, MYR/SGD/USD prices, valid private image, valid inventory & initial Stock In)
    $requiredProducts = @('DEMO-KB-001', 'DEMO-MS-002', 'DEMO-MON-003', 'DEMO-HUB-004', 'DEMO-SSD-005', 'DEMO-RTR-006')
    $requiredCurrencies = @('MYR', 'SGD', 'USD')
    $prodMap = $null
    if ($null -ne $SeedState.PSObject.Properties['products']) { $prodMap = $SeedState.products }
    foreach ($sku in $requiredProducts) {
        $prodObj = $null
        if ($null -ne $prodMap -and $prodMap.PSObject.Properties[$sku]) {
            $prodObj = $prodMap.$sku
        }
        if ($null -eq $prodObj -or -not [bool]$prodObj.exists) {
            $missing.Add("product:$sku")
            continue
        }
        if ($null -ne $prodObj.PSObject.Properties['is_active'] -and -not [bool]$prodObj.is_active) {
            $msg = "product:${sku}:inactive"
            $invalid.Add($msg)
            $unrepairable.Add($msg)
        }
        $presentCurrencies = @()
        if ($null -ne $prodObj.PSObject.Properties['currencies'] -and $null -ne $prodObj.currencies) {
            $presentCurrencies = @($prodObj.currencies)
        }
        foreach ($ccy in $requiredCurrencies) {
            if ($presentCurrencies -notcontains $ccy) {
                $missing.Add("product_price:${sku}:${ccy}")
            }
        }
        $imgRef = if ($null -ne $prodObj.PSObject.Properties['image_reference']) { [string]$prodObj.image_reference } else { '' }
        $hasValidImage = ($null -ne $prodObj.PSObject.Properties['has_valid_image'] -and [bool]$prodObj.has_valid_image)
        if (-not $hasValidImage) {
            if ([string]::IsNullOrWhiteSpace($imgRef)) {
                $missing.Add("product_image:$sku")
            } else {
                $msg = "product_image:${sku}:invalid_or_missing_file"
                $invalid.Add($msg)
                $unrepairable.Add($msg)
            }
        }

        # Inventory record, non-negative current_stock, and initial Stock In integrity
        $hasInventory = ($null -ne $prodObj.PSObject.Properties['has_inventory'] -and [bool]$prodObj.has_inventory)
        $prodIdStr = if ($null -ne $prodObj.PSObject.Properties['product_id'] -and $null -ne $prodObj.product_id) { [string]$prodObj.product_id } else { '' }
        $invIdStr = if ($null -ne $prodObj.PSObject.Properties['inventory_id'] -and $null -ne $prodObj.inventory_id) { [string]$prodObj.inventory_id } else { '' }
        $invProdIdStr = if ($null -ne $prodObj.PSObject.Properties['inventory_product_id'] -and $null -ne $prodObj.inventory_product_id) { [string]$prodObj.inventory_product_id } else { '' }

        if (-not $hasInventory -or [string]::IsNullOrWhiteSpace($invIdStr)) {
            $msg = "product_inventory:${sku}:missing_inventory_record"
            $invalid.Add($msg)
            $unrepairable.Add($msg)
        } else {
            if (-not [string]::IsNullOrWhiteSpace($prodIdStr) -and -not [string]::IsNullOrWhiteSpace($invProdIdStr) -and $invProdIdStr -ne $prodIdStr) {
                $msg = "product_inventory:${sku}:inventory_product_mismatch(expected_product=${prodIdStr},actual_product=${invProdIdStr})"
                $invalid.Add($msg)
                $unrepairable.Add($msg)
            }

            if ($null -eq $prodObj.PSObject.Properties['current_stock'] -or $null -eq $prodObj.current_stock) {
                $msg = "product_inventory:${sku}:null_current_stock"
                $invalid.Add($msg)
                $unrepairable.Add($msg)
            } else {
                $curStock = 0
                if (-not [int]::TryParse([string]$prodObj.current_stock, [ref]$curStock)) {
                    $msg = "product_inventory:${sku}:invalid_current_stock($($prodObj.current_stock))"
                    $invalid.Add($msg)
                    $unrepairable.Add($msg)
                } elseif ($curStock -lt 0) {
                    $msg = "product_inventory:${sku}:negative_current_stock(${curStock})"
                    $invalid.Add($msg)
                    $unrepairable.Add($msg)
                }
            }

            $stockInObj = if ($null -ne $prodObj.PSObject.Properties['initial_stock_in']) { $prodObj.initial_stock_in } else { $null }
            if ($null -eq $stockInObj -or -not [bool]$stockInObj.exists) {
                $missing.Add("product_inventory:${sku}:missing_initial_stock_in")
            } else {
                $txInvId = if ($null -ne $stockInObj.PSObject.Properties['inventory_id'] -and $null -ne $stockInObj.inventory_id) { [string]$stockInObj.inventory_id } else { '' }
                $txProdId = if ($null -ne $stockInObj.PSObject.Properties['product_id'] -and $null -ne $stockInObj.product_id) { [string]$stockInObj.product_id } else { '' }
                $txType = if ($null -ne $stockInObj.PSObject.Properties['transaction_type']) { [string]$stockInObj.transaction_type } else { '' }
                $txDir = if ($null -ne $stockInObj.PSObject.Properties['movement_direction']) { [string]$stockInObj.movement_direction } else { '' }
                $txQty = if ($null -ne $stockInObj.PSObject.Properties['quantity'] -and $null -ne $stockInObj.quantity) { [int]$stockInObj.quantity } else { 0 }

                if ($txInvId -ne $invIdStr) {
                    $msg = "product_inventory:${sku}:stock_in_inventory_mismatch(expected=${invIdStr},actual=${txInvId})"
                    $invalid.Add($msg)
                    $unrepairable.Add($msg)
                }
                if (-not [string]::IsNullOrWhiteSpace($prodIdStr) -and $txProdId -ne $prodIdStr) {
                    $msg = "product_inventory:${sku}:stock_in_product_mismatch(expected=${prodIdStr},actual=${txProdId})"
                    $invalid.Add($msg)
                    $unrepairable.Add($msg)
                }
                if ($txType -cne 'Stock In' -or $txDir -cne 'IN') {
                    $msg = "product_inventory:${sku}:stock_in_invalid_movement(expected=Stock In/IN,actual=${txType}/${txDir})"
                    $invalid.Add($msg)
                    $unrepairable.Add($msg)
                }
                if ($txQty -le 0) {
                    $msg = "product_inventory:${sku}:stock_in_nonpositive_quantity(${txQty})"
                    $invalid.Add($msg)
                    $unrepairable.Add($msg)
                }
            }
        }
    }

    # 4. Customer Default Saved Addresses (MY & SG)
    $addrMap = $null
    if ($null -ne $SeedState.PSObject.Properties['customer_addresses']) { $addrMap = $SeedState.customer_addresses }
    foreach ($custKey in @('customer_my', 'customer_sg')) {
        $addrObj = $null
        if ($null -ne $addrMap -and $addrMap.PSObject.Properties[$custKey]) {
            $addrObj = $addrMap.$custKey
        }
        if ($null -eq $addrObj -or -not [bool]$addrObj.has_default) {
            $missing.Add("default_address:$custKey")
        } elseif (-not [bool]$addrObj.default_matches_country) {
            $msg = "default_address:${custKey}:country_mismatch"
            $invalid.Add($msg)
            $unrepairable.Add($msg)
        } elseif (-not [bool]$addrObj.default_usable) {
            $msg = "default_address:${custKey}:unusable_fields"
            $invalid.Add($msg)
            $unrepairable.Add($msg)
        }
    }

    # 5. Sample Orders (exact business state & Order #3 Cancellation Restoration integrity)
    $orderMap = $null
    if ($null -ne $SeedState.PSObject.Properties['sample_orders']) { $orderMap = $SeedState.sample_orders }

    # Order #1: expected Paid + Processing
    $ord1 = if ($null -ne $orderMap -and $orderMap.PSObject.Properties['order_001']) { $orderMap.order_001 } else { $null }
    if ($null -eq $ord1 -or -not [bool]$ord1.exists) {
        $missing.Add('order:order_001')
    } else {
        $o1Status = [string]$ord1.order_status
        $o1Pay = [string]$ord1.payment_status
        if ($o1Status -cne 'Processing' -or $o1Pay -cne 'Paid') {
            $msg = "order:order_001:expected=Processing/Paid,actual=${o1Status}/${o1Pay}"
            $invalid.Add($msg)
            $safelyAdvanceable = ($o1Status -ceq 'Pending' -and ($o1Pay -ceq 'Unpaid' -or $o1Pay -ceq 'Paid'))
            if (-not $safelyAdvanceable) {
                $unrepairable.Add($msg)
            }
        }
    }

    # Order #2: expected Pending + Unpaid
    $ord2 = if ($null -ne $orderMap -and $orderMap.PSObject.Properties['order_002']) { $orderMap.order_002 } else { $null }
    if ($null -eq $ord2 -or -not [bool]$ord2.exists) {
        $missing.Add('order:order_002')
    } else {
        $o2Status = [string]$ord2.order_status
        $o2Pay = [string]$ord2.payment_status
        if ($o2Status -cne 'Pending' -or $o2Pay -cne 'Unpaid') {
            $msg = "order:order_002:expected=Pending/Unpaid,actual=${o2Status}/${o2Pay}"
            $invalid.Add($msg)
            $unrepairable.Add($msg)
        }
    }

    # Order #3: expected Cancelled + Unpaid + valid Cancellation Restoration linked 1-to-1 to Order #3 Sales Deduction(s)
    $ord3 = if ($null -ne $orderMap -and $orderMap.PSObject.Properties['order_003']) { $orderMap.order_003 } else { $null }
    if ($null -eq $ord3 -or -not [bool]$ord3.exists) {
        $missing.Add('order:order_003')
    } else {
        $o3Id = if ($null -ne $ord3.PSObject.Properties['order_id'] -and $null -ne $ord3.order_id) { [string]$ord3.order_id } else { '' }
        $o3Status = [string]$ord3.order_status
        $o3Pay = [string]$ord3.payment_status

        if ($o3Status -cne 'Cancelled' -or $o3Pay -cne 'Unpaid') {
            $msg = "order:order_003:expected=Cancelled/Unpaid,actual=${o3Status}/${o3Pay}"
            $invalid.Add($msg)
            $safelyCancellable = ($o3Status -ceq 'Pending' -and $o3Pay -ceq 'Unpaid')
            if (-not $safelyCancellable) {
                $unrepairable.Add($msg)
            }
        }

        if ($o3Status -ceq 'Cancelled') {
            $deductions = @()
            if ($null -ne $ord3.PSObject.Properties['sales_deductions'] -and $null -ne $ord3.sales_deductions) {
                $deductions = @($ord3.sales_deductions)
            }
            $restorations = @()
            if ($null -ne $ord3.PSObject.Properties['cancellation_restorations'] -and $null -ne $ord3.cancellation_restorations) {
                $restorations = @($ord3.cancellation_restorations)
            }

            if (@($deductions).Count -eq 0) {
                $msg = 'order:order_003:missing_sales_deduction'
                $invalid.Add($msg)
                $unrepairable.Add($msg)
            }
            if (@($restorations).Count -eq 0) {
                $msg = 'order:order_003:missing_cancellation_restoration'
                $invalid.Add($msg)
                $unrepairable.Add($msg)
            }

            $deductionsById = @{}
            foreach ($ded in $deductions) {
                $dedOrderId = if ($null -ne $ded.PSObject.Properties['order_id'] -and $null -ne $ded.order_id) { [string]$ded.order_id } else { '' }
                if ($dedOrderId -ne $o3Id) {
                    $msg = "order:order_003:sales_deduction_order_mismatch(expected=${o3Id},actual=${dedOrderId})"
                    $invalid.Add($msg)
                    $unrepairable.Add($msg)
                    continue
                }
                $deductionsById[[string]$ded.id] = $ded
            }

            $matchedDeductionIds = @{}
            foreach ($rest in $restorations) {
                $restOrderId = if ($null -ne $rest.PSObject.Properties['order_id'] -and $null -ne $rest.order_id) { [string]$rest.order_id } else { '' }
                $restRefId = if ($null -ne $rest.PSObject.Properties['restores_transaction_id'] -and $null -ne $rest.restores_transaction_id) { [string]$rest.restores_transaction_id } else { '' }
                $restInvId = if ($null -ne $rest.PSObject.Properties['inventory_id'] -and $null -ne $rest.inventory_id) { [string]$rest.inventory_id } else { '' }
                $restProdId = if ($null -ne $rest.PSObject.Properties['product_id'] -and $null -ne $rest.product_id) { [string]$rest.product_id } else { '' }
                $restQty = if ($null -ne $rest.PSObject.Properties['quantity'] -and $null -ne $rest.quantity) { [int]$rest.quantity } else { 0 }

                if ($restOrderId -ne $o3Id) {
                    $msg = "order:order_003:restoration_order_mismatch(expected=${o3Id},actual=${restOrderId})"
                    $invalid.Add($msg)
                    $unrepairable.Add($msg)
                }
                if ([string]::IsNullOrWhiteSpace($restRefId) -or -not $deductionsById.ContainsKey($restRefId)) {
                    $msg = "order:order_003:restoration_invalid_deduction_reference(ref=${restRefId})"
                    $invalid.Add($msg)
                    $unrepairable.Add($msg)
                    continue
                }
                if ($matchedDeductionIds.ContainsKey($restRefId)) {
                    $msg = "order:order_003:duplicate_restoration_reference(ref=${restRefId})"
                    $invalid.Add($msg)
                    $unrepairable.Add($msg)
                    continue
                }

                $origDed = $deductionsById[$restRefId]
                $origInvId = if ($null -ne $origDed.PSObject.Properties['inventory_id'] -and $null -ne $origDed.inventory_id) { [string]$origDed.inventory_id } else { '' }
                $origProdId = if ($null -ne $origDed.PSObject.Properties['product_id'] -and $null -ne $origDed.product_id) { [string]$origDed.product_id } else { '' }
                $origQty = if ($null -ne $origDed.PSObject.Properties['quantity'] -and $null -ne $origDed.quantity) { [int]$origDed.quantity } else { 0 }

                if ($restInvId -ne $origInvId) {
                    $msg = "order:order_003:restoration_inventory_mismatch(expected=${origInvId},actual=${restInvId})"
                    $invalid.Add($msg)
                    $unrepairable.Add($msg)
                }
                if ([string]::IsNullOrWhiteSpace($restProdId) -or [string]::IsNullOrWhiteSpace($origProdId) -or $restProdId -ne $origProdId) {
                    $msg = "order:order_003:restoration_product_mismatch(expected=${origProdId},actual=${restProdId})"
                    $invalid.Add($msg)
                    $unrepairable.Add($msg)
                }
                if ($restQty -le 0 -or $restQty -ne $origQty) {
                    $msg = "order:order_003:restoration_quantity_mismatch(expected=${origQty},actual=${restQty})"
                    $invalid.Add($msg)
                    $unrepairable.Add($msg)
                }
                $matchedDeductionIds[$restRefId] = $true
            }

            foreach ($dedId in $deductionsById.Keys) {
                if (-not $matchedDeductionIds.ContainsKey($dedId)) {
                    $msg = "order:order_003:unrestored_sales_deduction(deduction_id=${dedId})"
                    $invalid.Add($msg)
                    $unrepairable.Add($msg)
                }
            }
        }
    }

    return [pscustomobject]@{
        IsComplete         = ($missing.Count -eq 0 -and $invalid.Count -eq 0)
        CanSafelyRecover   = ($unrepairable.Count -eq 0)
        MissingEntities    = @($missing)
        InvalidStates      = @($invalid)
        UnrepairableIssues = @($unrepairable)
    }
}

if (-not (Test-Path $EnvPath)) {
    throw "Missing demo env file: $EnvPath. Run '.\scripts\demo-up.ps1 -Init' first."
}

$WebPort = [int](Get-EnvValue -Path $EnvPath -Key 'WEB_PORT' -Default '8080')
$BaseUrl = "http://localhost:$WebPort"

# Ensure stack is ready before provisioning
$ready = Invoke-WebRequest -Uri "$BaseUrl/api/ready" -UseBasicParsing -TimeoutSec 10
if ($ready.StatusCode -ne 200) {
    throw "Demo API is not ready (/api/ready -> $($ready.StatusCode))."
}

# Check full Demo business state across accounts, categories, products, prices, images, inventory, addresses, and orders
$phpCheckSeeded = @'
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$accountSpecs = [
    'admin'       => ['email' => 'demo.admin@demo.stockflow.local',       'role' => 'Admin',    'country' => null],
    'manager'     => ['email' => 'demo.manager@demo.stockflow.local',     'role' => 'Manager',  'country' => null],
    'staff'       => ['email' => 'demo.staff@demo.stockflow.local',       'role' => 'Staff',    'country' => null],
    'viewer'      => ['email' => 'demo.viewer@demo.stockflow.local',      'role' => 'Viewer',   'country' => null],
    'customer_my' => ['email' => 'demo.customer.my@demo.stockflow.local', 'role' => 'Customer', 'country' => 'MY'],
    'customer_sg' => ['email' => 'demo.customer.sg@demo.stockflow.local', 'role' => 'Customer', 'country' => 'SG'],
];

$accountsState = [];
$customerModels = [];
foreach ($accountSpecs as $key => $spec) {
    $u = App\Models\User::query()->where('email', $spec['email'])->first();
    $exists = $u !== null;
    $roles = $exists
        ? $u->roles()->orderBy('role_name')->pluck('role_name')->values()->all()
        : [];
    $exactRoleMatch = $exists && count($roles) === 1 && $roles[0] === $spec['role'];
    $countryOk = $exists && ($u->account_country === $spec['country']);
    $accountsState[$key] = [
        'exists'        => $exists,
        'expected_role' => $spec['role'],
        'roles'         => $roles,
        'country_ok'    => $countryOk,
        'ready'         => $exists && $exactRoleMatch && $countryOk,
    ];
    if ($spec['role'] === 'Customer') {
        $customerModels[$key] = ['user' => $u, 'expected_country' => $spec['country']];
    }
}

$requiredCategories = ['Smart Electronics', 'Workspace Essentials', 'Storage & Networking'];
$categoriesState = [];
foreach ($requiredCategories as $catName) {
    $cat = App\Models\Category::query()->where('name', $catName)->first();
    $categoriesState[$catName] = [
        'exists'    => $cat !== null,
        'is_active' => $cat !== null ? (bool) $cat->is_active : false,
    ];
}

$requiredSkus = ['DEMO-KB-001', 'DEMO-MS-002', 'DEMO-MON-003', 'DEMO-HUB-004', 'DEMO-SSD-005', 'DEMO-RTR-006'];
$productsState = [];
$disk = Illuminate\Support\Facades\Storage::disk('product_images');
foreach ($requiredSkus as $sku) {
    $prod = App\Models\Product::query()->where('sku', $sku)->with(['prices', 'inventory'])->first();
    if ($prod === null) {
        $productsState[$sku] = [
            'exists'               => false,
            'product_id'           => null,
            'is_active'            => false,
            'currencies'           => [],
            'image_reference'      => null,
            'has_valid_image'      => false,
            'has_inventory'        => false,
            'inventory_id'         => null,
            'inventory_product_id' => null,
            'current_stock'        => null,
            'initial_stock_in'     => null,
            'has_initial_stock_in' => false,
        ];
        continue;
    }
    $currencies = $prod->prices->pluck('currency_code')->values()->all();
    $imgRef = $prod->image_reference;
    $imgFormatOk = is_string($imgRef) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\.(jpg|jpeg|png|webp)\z/i', $imgRef) === 1;
    $hasValidImage = $imgFormatOk && $disk->exists($imgRef);
    $inv = $prod->inventory;
    $stockInTx = App\Models\InventoryTransaction::query()
        ->where('idempotency_key', 'demo-stock-in-' . $sku)
        ->with('inventory')
        ->first();
    $initialStockIn = null;
    if ($stockInTx !== null) {
        $initialStockIn = [
            'exists'             => true,
            'inventory_id'       => (string) $stockInTx->inventory_id,
            'product_id'         => $stockInTx->inventory !== null ? (string) $stockInTx->inventory->product_id : null,
            'transaction_type'   => $stockInTx->transaction_type,
            'movement_direction' => $stockInTx->movement_direction,
            'quantity'           => (int) $stockInTx->quantity,
        ];
    }
    $hasValidInitialStockIn = $inv !== null
        && $stockInTx !== null
        && (int) $stockInTx->inventory_id === (int) $inv->getKey()
        && $stockInTx->inventory !== null
        && (int) $stockInTx->inventory->product_id === (int) $prod->getKey()
        && $stockInTx->transaction_type === 'Stock In'
        && $stockInTx->movement_direction === 'IN'
        && (int) $stockInTx->quantity > 0;
    $productsState[$sku] = [
        'exists'               => true,
        'product_id'           => (string) $prod->getKey(),
        'is_active'            => (bool) $prod->is_active,
        'currencies'           => $currencies,
        'image_reference'      => $imgRef,
        'has_valid_image'      => $hasValidImage,
        'has_inventory'        => $inv !== null,
        'inventory_id'         => $inv !== null ? (string) $inv->getKey() : null,
        'inventory_product_id' => $inv !== null ? (string) $inv->product_id : null,
        'current_stock'        => $inv !== null ? (int) $inv->current_stock : null,
        'initial_stock_in'     => $initialStockIn,
        'has_initial_stock_in' => $hasValidInitialStockIn,
    ];
}

$customerAddressesState = [];
foreach ($customerModels as $custKey => $info) {
    $u = $info['user'];
    $expectedCountry = $info['expected_country'];
    if ($u === null) {
        $customerAddressesState[$custKey] = [
            'has_default'             => false,
            'default_matches_country' => false,
            'default_usable'          => false,
        ];
        continue;
    }
    $defAddr = App\Models\SavedAddress::query()
        ->where('user_id', $u->getKey())
        ->where('is_default', true)
        ->first();
    $usable = $defAddr !== null
        && trim((string) $defAddr->recipient_full_name) !== ''
        && trim((string) $defAddr->contact_phone_number) !== ''
        && trim((string) $defAddr->address_line_1) !== ''
        && trim((string) $defAddr->city_or_town) !== ''
        && trim((string) $defAddr->state_or_province) !== ''
        && trim((string) $defAddr->postal_code) !== '';
    $customerAddressesState[$custKey] = [
        'has_default'             => $defAddr !== null,
        'default_matches_country' => $defAddr !== null && $defAddr->country === $expectedCountry,
        'default_usable'          => $usable,
    ];
}

$orderKeys = [
    'order_001' => 'demo-checkout-order-001',
    'order_002' => 'demo-checkout-order-002',
    'order_003' => 'demo-checkout-order-003',
];
$sampleOrders = [];
foreach ($orderKeys as $oKey => $idemKey) {
    $rec = App\Models\CheckoutIdempotency::query()
        ->where('idempotency_key', $idemKey)
        ->where('outcome_status', App\Models\CheckoutIdempotency::OUTCOME_SUCCEEDED)
        ->whereNotNull('order_id')
        ->with('order')
        ->first();
    $ord = $rec?->order;
    $salesDeductions = [];
    $cancellationRestorations = [];
    if ($ord !== null && $oKey === 'order_003') {
        $deductions = App\Models\InventoryTransaction::query()
            ->where('order_id', $ord->getKey())
            ->where('transaction_type', 'Sales Deduction')
            ->where('movement_direction', 'OUT')
            ->with('inventory')
            ->get();
        foreach ($deductions as $ded) {
            $salesDeductions[] = [
                'id'           => (string) $ded->getKey(),
                'order_id'     => $ded->order_id !== null ? (string) $ded->order_id : null,
                'inventory_id' => (string) $ded->inventory_id,
                'product_id'   => $ded->inventory !== null ? (string) $ded->inventory->product_id : null,
                'quantity'     => (int) $ded->quantity,
            ];
        }
        $restorations = App\Models\InventoryTransaction::query()
            ->where('order_id', $ord->getKey())
            ->where('transaction_type', 'Cancellation Restoration')
            ->where('movement_direction', 'IN')
            ->with('inventory')
            ->get();
        foreach ($restorations as $rest) {
            $cancellationRestorations[] = [
                'id'                      => (string) $rest->getKey(),
                'order_id'                => $rest->order_id !== null ? (string) $rest->order_id : null,
                'inventory_id'            => (string) $rest->inventory_id,
                'product_id'              => $rest->inventory !== null ? (string) $rest->inventory->product_id : null,
                'quantity'                => (int) $rest->quantity,
                'restores_transaction_id' => $rest->restores_transaction_id !== null ? (string) $rest->restores_transaction_id : null,
            ];
        }
    }
    $sampleOrders[$oKey] = [
        'exists'                    => $ord !== null,
        'order_id'                  => $ord !== null ? (string) $ord->getKey() : null,
        'order_status'              => $ord?->order_status,
        'payment_status'            => $ord?->payment_status,
        'sales_deductions'          => $salesDeductions,
        'cancellation_restorations' => $cancellationRestorations,
    ];
}

$sampleAdjExists = App\Models\InventoryTransaction::query()
    ->where('idempotency_key', 'demo-adj-hub-001')
    ->where('transaction_type', 'Stock Adjustment')
    ->exists();

echo json_encode([
    'accounts'                 => $accountsState,
    'categories'               => $categoriesState,
    'products'                 => $productsState,
    'customer_addresses'       => $customerAddressesState,
    'sample_orders'            => $sampleOrders,
    'sample_adjustment_exists' => $sampleAdjExists,
], JSON_THROW_ON_ERROR);
'@

$seedStateRaw = & docker compose -p $ProjectName --env-file $EnvPath -f $ComposeBase -f $ComposeLocal exec -T app php -r $phpCheckSeeded | Select-Object -Last 1
if ($LASTEXITCODE -ne 0 -or [string]::IsNullOrWhiteSpace($seedStateRaw)) {
    throw 'Failed to query stockflow-demo database.'
}
$seedState = $seedStateRaw.Trim() | ConvertFrom-Json
$completeness = Test-DemoSeedCompleteness -SeedState $seedState
if ($completeness.IsComplete) {
    Write-Host 'Demo environment already completely provisioned and verified (6 accounts, 3 categories, 6 products with prices/images/stock, 2 default addresses, and 3 sample orders with exact business states). Skipping duplicate seeding.' -ForegroundColor Yellow
    return
}

if (-not $completeness.CanSafelyRecover) {
    throw "Demo environment has inconsistent business state that cannot be safely auto-repaired without manual review. Discrepancies: $($completeness.UnrepairableIssues -join '; ')"
}

$missingSummary = if (@($completeness.MissingEntities).Count -gt 0) { $completeness.MissingEntities -join ', ' } else { 'none' }
$invalidSummary = if (@($completeness.InvalidStates).Count -gt 0) { $completeness.InvalidStates -join ', ' } else { 'none' }
Write-Host "Incomplete Demo state detected (missing: $missingSummary | safely repairable states: $invalidSummary). Running safe idempotent provisioning..." -ForegroundColor Cyan

$hasDemoAdmin = [bool]$seedState.accounts.admin.exists
$hasCustMy = [bool]$seedState.accounts.customer_my.exists
$hasCustSg = [bool]$seedState.accounts.customer_sg.exists

# 1. Protect and verify credential directory and file ACLs BEFORE reading any existing credentials
$credDir = Join-Path $env:USERPROFILE '.stockflow-demo'
$credFile = Join-Path $credDir 'credentials.txt'
$credState = Open-ProtectedDemoCredentials -DirectoryPath $credDir -FilePath $credFile
$existingCreds = $credState.Credentials
$credentialsChanged = -not $credState.FileExisted

$accountDefinitions = @(
    @{ Key = 'admin';       Name = 'Demo Admin';   Email = 'demo.admin@demo.stockflow.local';       Role = 'Admin';    Country = $null }
    @{ Key = 'manager';     Name = 'Demo Manager'; Email = 'demo.manager@demo.stockflow.local';     Role = 'Manager';  Country = $null }
    @{ Key = 'staff';       Name = 'Demo Staff';   Email = 'demo.staff@demo.stockflow.local';       Role = 'Staff';    Country = $null }
    @{ Key = 'viewer';      Name = 'Demo Viewer';  Email = 'demo.viewer@demo.stockflow.local';      Role = 'Viewer';   Country = $null }
    @{ Key = 'customer_my'; Name = 'Aiman Hakim';  Email = 'demo.customer.my@demo.stockflow.local'; Role = 'Customer'; Country = 'MY' }
    @{ Key = 'customer_sg'; Name = 'Cheryl Tan';   Email = 'demo.customer.sg@demo.stockflow.local'; Role = 'Customer'; Country = 'SG' }
)

$accounts = [ordered]@{}
foreach ($def in $accountDefinitions) {
    if ($existingCreds.ContainsKey($def.Email)) {
        $pw = $existingCreds[$def.Email]
        $pwGenerated = $false
    } else {
        $pw = New-DemoPassword
        $pwGenerated = $true
        $credentialsChanged = $true
    }
    $accounts[$def.Key] = @{
        Name        = $def.Name
        Email       = $def.Email
        Role        = $def.Role
        Country     = $def.Country
        Password    = $pw
        IsGenerated = $pwGenerated
    }
}

# Write updated credentials ONLY if file was newly created or missing accounts needed passwords (post-write ACL verified inside Write-PrivateCredentialFile)
if ($credentialsChanged) {
    $credLines = @(
        "# StockFlow Local Docker Demo Credentials (Compose project: $ProjectName)"
        "# Generated UTC: $((Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ'))"
        '# PRIVATE LOCAL FILE — NEVER commit to Git or share publicly.'
        ''
    )
    foreach ($entry in $accounts.GetEnumerator()) {
        $a = $entry.Value
        $countryLabel = if ($a.Country) { $a.Country } else { 'N/A' }
        $credLines += "[$($a.Role) | Country=$countryLabel] $($a.Email) | $($a.Password)"
    }
    Write-PrivateCredentialFile -DirectoryPath $credDir -FilePath $credFile -Content (($credLines -join "`r`n") + "`r`n")
}

# 2. Helper to create authenticated Sanctum cookie session over same-origin HTTP
function New-ApiSession {
    param([string]$Email, [string]$Password)
    $session = New-Object Microsoft.PowerShell.Commands.WebRequestSession
    $null = Invoke-WebRequest -Uri "$BaseUrl/sanctum/csrf-cookie" -WebSession $session -UseBasicParsing -TimeoutSec 15
    $xsrf = [System.Uri]::UnescapeDataString(($session.Cookies.GetCookies($BaseUrl)['XSRF-TOKEN']).Value)
    $body = (@{ email = $Email; password = $Password } | ConvertTo-Json -Compress)
    $resp = Invoke-WebRequest -Uri "$BaseUrl/api/login" -Method Post -WebSession $session -UseBasicParsing -TimeoutSec 15 `
        -Headers @{ Accept = 'application/json'; Origin = $BaseUrl; Referer = "$BaseUrl/login"; 'X-XSRF-TOKEN' = $xsrf } `
        -ContentType 'application/json' -Body $body
    if ($resp.StatusCode -ne 200) {
        throw "Login failed for $Email (HTTP $($resp.StatusCode))"
    }
    return $session
}

function Sync-ExistingUserPassword {
    param([string]$Email, [string]$Password)
    $payload = (@{ email = $Email; password = $Password } | ConvertTo-Json -Compress)
    $phpSyncPw = @'
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$d = json_decode(ltrim(stream_get_contents(STDIN), chr(239).chr(187).chr(191)), true, 512, JSON_THROW_ON_ERROR);
$u = App\Models\User::query()->where('email', $d['email'])->firstOrFail();
$u->password = $d['password'];
$u->save();
'@
    $payload | & docker compose -p $ProjectName --env-file $EnvPath -f $ComposeBase -f $ComposeLocal exec -T app php -r $phpSyncPw | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "Failed to sync password for $Email" }
}

function Ensure-ApiSession {
    param([hashtable]$Account)
    try {
        return (New-ApiSession -Email $Account.Email -Password $Account.Password)
    } catch {
        Write-Host "Resuming incomplete Demo initialization: syncing password for $($Account.Email) via stdin..."
        Sync-ExistingUserPassword -Email $Account.Email -Password $Account.Password
        return (New-ApiSession -Email $Account.Email -Password $Account.Password)
    }
}

# 3. Provision initial Demo Admin via official Artisan command (--password-stdin; no secret in argv)
if (-not $hasDemoAdmin) {
    Write-Host 'Provisioning Demo Admin via stockflow:create-first-admin...'
    $accounts.admin.Password | & docker compose -p $ProjectName --env-file $EnvPath -f $ComposeBase -f $ComposeLocal exec -T app `
        php artisan stockflow:create-first-admin `
        --name="$($accounts.admin.Name)" `
        --email="$($accounts.admin.Email)" `
        --password-stdin | Out-Null
    if ($LASTEXITCODE -ne 0) {
        throw 'Failed to provision Demo Admin via stockflow:create-first-admin.'
    }
    $adminSession = New-ApiSession -Email $accounts.admin.Email -Password $accounts.admin.Password
} else {
    $adminSession = Ensure-ApiSession -Account $accounts.admin
}

function Invoke-ApiJson {
    param(
        [Microsoft.PowerShell.Commands.WebRequestSession]$Session,
        [string]$Method,
        [string]$Path,
        [hashtable]$Body = $null
    )
    $xsrf = [System.Uri]::UnescapeDataString(($Session.Cookies.GetCookies($BaseUrl)['XSRF-TOKEN']).Value)
    $headers = @{ Accept = 'application/json'; Origin = $BaseUrl; Referer = "$BaseUrl/"; 'X-XSRF-TOKEN' = $xsrf }
    $params = @{
        Uri             = "$BaseUrl$Path"
        Method          = $Method
        WebSession      = $Session
        Headers         = $headers
        UseBasicParsing = $true
        TimeoutSec      = 20
    }
    if ($null -ne $Body) {
        $params.ContentType = 'application/json'
        $params.Body = ($Body | ConvertTo-Json -Depth 10 -Compress)
    }
    try {
        $resp = Invoke-WebRequest @params
    } catch [System.Net.WebException] {
        $errBody = ''
        $errCode = ''
        if ($_.Exception.Response) {
            $errCode = [int]$_.Exception.Response.StatusCode
            $sr = New-Object System.IO.StreamReader($_.Exception.Response.GetResponseStream())
            $errBody = $sr.ReadToEnd()
            $sr.Dispose()
        }
        throw "API $Method $Path failed (HTTP $errCode): $errBody"
    }
    if ([string]::IsNullOrWhiteSpace($resp.Content)) { return $null }
    return ($resp.Content | ConvertFrom-Json)
}

function Register-DemoCustomer {
    param([hashtable]$Account)
    $session = New-Object Microsoft.PowerShell.Commands.WebRequestSession
    $null = Invoke-WebRequest -Uri "$BaseUrl/sanctum/csrf-cookie" -WebSession $session -UseBasicParsing -TimeoutSec 15
    $xsrf = [System.Uri]::UnescapeDataString(($session.Cookies.GetCookies($BaseUrl)['XSRF-TOKEN']).Value)
    $body = (@{
        name     = $Account.Name
        email    = $Account.Email
        password = $Account.Password
        country  = $Account.Country
    } | ConvertTo-Json -Compress)
    $resp = Invoke-WebRequest -Uri "$BaseUrl/api/register" -Method Post -WebSession $session -UseBasicParsing -TimeoutSec 15 `
        -Headers @{ Accept = 'application/json'; Origin = $BaseUrl; Referer = "$BaseUrl/register"; 'X-XSRF-TOKEN' = $xsrf } `
        -ContentType 'application/json' -Body $body
    if ($resp.StatusCode -ne 201) {
        throw "Customer registration failed for $($Account.Email) (HTTP $($resp.StatusCode))"
    }
    return $session
}

# 4. Provision missing internal accounts (Manager, Staff, Viewer) safely via stdin JSON + Admin PUT /api/users/{id}/roles
Write-Host 'Ensuring internal Demo accounts (Manager, Staff, Viewer)...'
$internalPayload = @(
    @{ name = $accounts.manager.Name; email = $accounts.manager.Email; password = $accounts.manager.Password; role = 'Manager' }
    @{ name = $accounts.staff.Name;   email = $accounts.staff.Email;   password = $accounts.staff.Password;   role = 'Staff' }
    @{ name = $accounts.viewer.Name;  email = $accounts.viewer.Email;  password = $accounts.viewer.Password;  role = 'Viewer' }
) | ConvertTo-Json -Compress

$phpCreateInternal = @'
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$rows = json_decode(ltrim(stream_get_contents(STDIN), chr(239).chr(187).chr(191)), true, 512, JSON_THROW_ON_ERROR);
$out = [];
foreach ($rows as $row) {
    $user = App\Models\User::query()->where('email', $row['email'])->first();
    if ($user === null) {
        $user = new App\Models\User();
        $user->email = $row['email'];
        $user->name = $row['name'];
        $user->password = $row['password'];
        $user->account_country = null;
        $user->save();
    }
    $out[$row['role']] = (string) $user->getKey();
}
echo json_encode($out, JSON_THROW_ON_ERROR);
'@

$internalIdsJson = $internalPayload | & docker compose -p $ProjectName --env-file $EnvPath -f $ComposeBase -f $ComposeLocal exec -T app php -r $phpCreateInternal
if ($LASTEXITCODE -ne 0) {
    throw 'Failed to ensure internal Demo users.'
}
$internalIds = $internalIdsJson | ConvertFrom-Json

# Assign roles via real Admin HTTP API (PUT /api/users/{id}/roles)
foreach ($roleName in @('Manager', 'Staff', 'Viewer')) {
    $acctKey = $roleName.ToLower()
    if (-not [bool]$seedState.accounts.$acctKey.ready) {
        $uid = $internalIds.$roleName
        $null = Invoke-ApiJson -Session $adminSession -Method Put -Path "/api/users/$uid/roles" -Body @{ roles = @($roleName) }
    }
}

# Register (or safely resume) the 2 Demo Customers via real POST /api/register
Write-Host 'Ensuring Demo Customers (MY, SG) via POST /api/register...'
if ($hasCustMy) {
    $custMySession = Ensure-ApiSession -Account $accounts.customer_my
} else {
    $custMySession = Register-DemoCustomer -Account $accounts.customer_my
}

if ($hasCustSg) {
    $custSgSession = Ensure-ApiSession -Account $accounts.customer_sg
} else {
    $custSgSession = Register-DemoCustomer -Account $accounts.customer_sg
}

# 5. Seed Demo Categories, Products, Multi-Currency Prices, and Product Images via real APIs
Write-Host 'Creating Demo Categories, Products, Prices, and Product Images...'
$managerSession = Ensure-ApiSession -Account $accounts.manager
$staffSession = Ensure-ApiSession -Account $accounts.staff

$existingCats = @((Invoke-ApiJson -Session $managerSession -Method Get -Path '/api/categories?per_page=50').data)
function Ensure-Category {
    param([string]$Name)
    $found = $existingCats | Where-Object { $_.name -eq $Name } | Select-Object -First 1
    if ($found) { return $found.id }
    return (Invoke-ApiJson -Session $managerSession -Method Post -Path '/api/categories' -Body @{ name = $Name }).data.id
}

$catElectronics = Ensure-Category -Name 'Smart Electronics'
$catWorkspace   = Ensure-Category -Name 'Workspace Essentials'
$catStorage     = Ensure-Category -Name 'Storage & Networking'

$productSpecs = @(
    @{ Name = 'Mechanical Keyboard TKL';   Sku = 'DEMO-KB-001';  Cat = $catElectronics; Desc = 'Compact tenkeyless mechanical keyboard with hot-swappable tactile switches.'; MYR = '349.00'; MYR_COST = '210.00'; SGD = '109.00'; SGD_COST = '65.00';  USD = '79.00';  USD_COST = '48.00';  Stock = 35; Rgb = @(37, 99, 235) }
    @{ Name = 'Ergonomic Wireless Mouse';  Sku = 'DEMO-MS-002';  Cat = $catElectronics; Desc = 'Dual-mode wireless mouse with precision optical sensor and USB-C charging.'; MYR = '189.00'; MYR_COST = '105.00'; SGD = '59.00';  SGD_COST = '33.00';  USD = '45.00';  USD_COST = '25.00';  Stock = 48; Rgb = @(16, 185, 129) }
    @{ Name = '27-Inch 4K IPS Monitor';    Sku = 'DEMO-MON-003'; Cat = $catWorkspace;   Desc = 'Color-accurate 27-inch 4K display with USB-C power delivery.';              MYR = '1499.00'; MYR_COST = '980.00'; SGD = '459.00'; SGD_COST = '300.00'; USD = '339.00'; USD_COST = '220.00'; Stock = 14; Rgb = @(99, 102, 241) }
    @{ Name = 'Aluminum USB-C 7-in-1 Hub'; Sku = 'DEMO-HUB-004'; Cat = $catWorkspace;   Desc = 'Compact aluminum USB-C hub with 4K HDMI, Gigabit Ethernet, and PD.';       MYR = '145.00'; MYR_COST = '78.00';  SGD = '45.00';  SGD_COST = '24.00';  USD = '34.00';  USD_COST = '18.00';  Stock = 60; Rgb = @(245, 158, 11) }
    @{ Name = '1TB NVMe Portable SSD';     Sku = 'DEMO-SSD-005'; Cat = $catStorage;     Desc = 'High-speed 1TB USB 3.2 Gen 2 NVMe portable solid-state drive.';            MYR = '399.00'; MYR_COST = '255.00'; SGD = '125.00'; SGD_COST = '80.00';  USD = '89.00';  USD_COST = '58.00';  Stock = 22; Rgb = @(239, 68, 68) }
    @{ Name = 'Wi-Fi 6 Dual-Band Router';  Sku = 'DEMO-RTR-006'; Cat = $catStorage;     Desc = 'AX3000 dual-band Wi-Fi 6 router for high-density home offices.';           MYR = '289.00'; MYR_COST = '175.00'; SGD = '89.00';  SGD_COST = '54.00';  USD = '65.00';  USD_COST = '40.00';  Stock = 18; Rgb = @(20, 184, 166) }
)

# Generate a valid 64x64 solid-RGB PNG using pure .NET MemoryStream + DeflateStream (zero external dependencies)
function New-SolidPngBytes {
    param([int]$R, [int]$G, [int]$B)
    function Get-Crc32([byte[]]$Data) {
        [int64]$crc = 4294967295L
        foreach ($byte in $Data) {
            $crc = $crc -bxor [int64]$byte
            for ($k = 0; $k -lt 8; $k++) {
                if (($crc -band 1L) -ne 0L) { $crc = ($crc -shr 1) -bxor 3988292384L } else { $crc = $crc -shr 1 }
            }
        }
        return [uint32]($crc -bxor 4294967295L)
    }
    function ConvertTo-BE32([uint32]$Val) {
        $b = [byte[]]@(
            [byte](($Val -shr 24) -band 0xFF),
            [byte](($Val -shr 16) -band 0xFF),
            [byte](($Val -shr 8) -band 0xFF),
            [byte]($Val -band 0xFF)
        )
        return ,$b
    }
    function Write-PngChunk([System.IO.MemoryStream]$Stream, [string]$Type, [byte[]]$Data) {
        $typeBytes = [System.Text.Encoding]::ASCII.GetBytes($Type)
        $lenBytes = ConvertTo-BE32 ([uint32]$Data.Length)
        $crcInput = New-Object byte[] ($typeBytes.Length + $Data.Length)
        [Array]::Copy($typeBytes, 0, $crcInput, 0, $typeBytes.Length)
        if ($Data.Length -gt 0) { [Array]::Copy($Data, 0, $crcInput, $typeBytes.Length, $Data.Length) }
        $crcBytes = ConvertTo-BE32 (Get-Crc32 $crcInput)
        $Stream.Write($lenBytes, 0, 4)
        $Stream.Write($crcInput, 0, $crcInput.Length)
        $Stream.Write($crcBytes, 0, 4)
    }

    $w = 64; $h = 64
    $ihdrStream = New-Object System.IO.MemoryStream
    $wb = ConvertTo-BE32 $w
    $hb = ConvertTo-BE32 $h
    $ihdrStream.Write($wb, 0, 4)
    $ihdrStream.Write($hb, 0, 4)
    $ihdrTail = [byte[]]@(8, 2, 0, 0, 0)
    $ihdrStream.Write($ihdrTail, 0, 5)
    $ihdrBytes = $ihdrStream.ToArray()
    $ihdrStream.Dispose()

    $raw = New-Object byte[] ($h * (1 + $w * 3))
    for ($y = 0; $y -lt $h; $y++) {
        $rowStart = $y * (1 + $w * 3)
        $raw[$rowStart] = 0
        for ($x = 0; $x -lt $w; $x++) {
            $idx = $rowStart + 1 + ($x * 3)
            $raw[$idx] = [byte]$R
            $raw[$idx + 1] = [byte]$G
            $raw[$idx + 2] = [byte]$B
        }
    }

    $ms = New-Object System.IO.MemoryStream
    $ms.WriteByte(0x78)
    $ms.WriteByte(0x9C)
    $ds = New-Object System.IO.Compression.DeflateStream($ms, [System.IO.Compression.CompressionMode]::Compress, $true)
    $ds.Write($raw, 0, $raw.Length)
    $ds.Dispose()
    [uint32]$s1 = 1; [uint32]$s2 = 0
    foreach ($byte in $raw) {
        $s1 = ($s1 + $byte) % 65521
        $s2 = ($s2 + $s1) % 65521
    }
    $adler = ConvertTo-BE32 (($s2 -shl 16) -bor $s1)
    $ms.Write($adler, 0, 4)
    $idatData = $ms.ToArray()
    $ms.Dispose()

    $outStream = New-Object System.IO.MemoryStream
    $sig = [byte[]]@(137, 80, 78, 71, 13, 10, 26, 10)
    $outStream.Write($sig, 0, 8)
    Write-PngChunk $outStream 'IHDR' $ihdrBytes
    Write-PngChunk $outStream 'IDAT' $idatData
    Write-PngChunk $outStream 'IEND' ([byte[]]@())
    $png = $outStream.ToArray()
    $outStream.Dispose()
    return ,$png
}

function Upload-ProductPng {
    param(
        [Microsoft.PowerShell.Commands.WebRequestSession]$Session,
        [string]$ProductId,
        [string]$FileName,
        [byte[]]$PngBytes
    )
    $xsrf = [System.Uri]::UnescapeDataString(($Session.Cookies.GetCookies($BaseUrl)['XSRF-TOKEN']).Value)
    $boundary = '----StockFlowDemoBoundary' + [Guid]::NewGuid().ToString('N')
    $ms = New-Object System.IO.MemoryStream
    $enc = [System.Text.Encoding]::ASCII
    $header = "--$boundary`r`nContent-Disposition: form-data; name=`"image`"; filename=`"$FileName`"`r`nContent-Type: image/png`r`n`r`n"
    $footer = "`r`n--$boundary--`r`n"
    $hBytes = $enc.GetBytes($header)
    $fBytes = $enc.GetBytes($footer)
    $ms.Write($hBytes, 0, $hBytes.Length)
    $ms.Write($PngBytes, 0, $PngBytes.Length)
    $ms.Write($fBytes, 0, $fBytes.Length)
    $payload = $ms.ToArray()
    $ms.Dispose()

    $resp = Invoke-WebRequest -Uri "$BaseUrl/api/products/$ProductId/image" -Method Post -WebSession $Session -UseBasicParsing -TimeoutSec 20 `
        -Headers @{ Accept = 'application/json'; Origin = $BaseUrl; Referer = "$BaseUrl/products/$ProductId/edit"; 'X-XSRF-TOKEN' = $xsrf } `
        -ContentType "multipart/form-data; boundary=$boundary" -Body $payload
    if ($resp.StatusCode -ne 200) {
        throw "Product image upload failed for product $ProductId (HTTP $($resp.StatusCode))"
    }
}

$existingProds = @((Invoke-ApiJson -Session $managerSession -Method Get -Path '/api/products?per_page=50').data)
$createdProducts = @{}
foreach ($spec in $productSpecs) {
    $existingProd = $existingProds | Where-Object { $_.sku -eq $spec.Sku } | Select-Object -First 1
    if ($existingProd) {
        $prod = $existingProd
    } else {
        $prod = (Invoke-ApiJson -Session $managerSession -Method Post -Path '/api/products' -Body @{
            name        = $spec.Name
            sku         = $spec.Sku
            description = $spec.Desc
            category_id = [int]$spec.Cat
        }).data
    }
    $pidStr = [string]$prod.id
    $createdProducts[$spec.Sku] = $pidStr

    $prodState = $null
    if ($null -ne $seedState.products -and $seedState.products.PSObject.Properties[$spec.Sku]) {
        $prodState = $seedState.products.($spec.Sku)
    }
    $existingCurrencies = @()
    if ($null -ne $prodState -and $null -ne $prodState.currencies) {
        $existingCurrencies = @($prodState.currencies)
    }

    # Multi-currency pricing (MYR, SGD, USD) — only create missing currencies to avoid unnecessary price_version bumps
    foreach ($ccy in @('MYR', 'SGD', 'USD')) {
        if ($existingCurrencies -notcontains $ccy) {
            $null = Invoke-ApiJson -Session $managerSession -Method Put -Path "/api/products/$pidStr/prices/$ccy" -Body @{
                selling_price = $spec[$ccy]
                cost_price    = $spec["${ccy}_COST"]
            }
        }
    }

    # Upload private PNG Product Image only if not already set (idempotent recovery)
    if ([string]::IsNullOrWhiteSpace([string]$prod.image_reference)) {
        $pngBytes = New-SolidPngBytes -R $spec.Rgb[0] -G $spec.Rgb[1] -B $spec.Rgb[2]
        Upload-ProductPng -Session $managerSession -ProductId $pidStr -FileName "$($spec.Sku.ToLower()).png" -PngBytes $pngBytes
    }

    # Initial Stock In via Staff role (only if not yet recorded; idempotency_key also guards against duplicates)
    if ($null -eq $prodState -or -not [bool]$prodState.has_initial_stock_in) {
        $null = Invoke-ApiJson -Session $staffSession -Method Post -Path "/api/inventory/$pidStr/stock-in" -Body @{
            quantity        = [int]$spec.Stock
            reason          = "Initial demo warehouse stock receiving for $($spec.Sku)"
            idempotency_key = "demo-stock-in-$($spec.Sku)"
        }
    }
}

# Sample Stock Adjustment (Manager) — only if not yet recorded
if (-not [bool]$seedState.sample_adjustment_exists) {
    $null = Invoke-ApiJson -Session $managerSession -Method Post -Path "/api/inventory/$($createdProducts['DEMO-HUB-004'])/adjustments" -Body @{
        quantity        = -2
        reason          = 'Demo warehouse cycle count: 2 damaged retail boxes written off'
        idempotency_key = 'demo-adj-hub-001'
    }
}

# 6. Seed Saved Addresses and 3 Realistic Demo Orders (Processing/Paid, Pending/Unpaid, Cancelled/Restored)
Write-Host 'Creating Demo Saved Addresses and sample Orders (Paid/Processing, Pending/Unpaid, Cancelled)...'
$myAddrs = @((Invoke-ApiJson -Session $custMySession -Method Get -Path '/api/saved-addresses').data | Where-Object { $_.country -eq 'MY' })
if ($myAddrs.Count -gt 0) {
    $addrMyObj = ($myAddrs | Where-Object { $_.is_default } | Select-Object -First 1)
    if (-not $addrMyObj) { $addrMyObj = $myAddrs[0] }
    $addrMy = [string]$addrMyObj.id
    if (-not [bool]$addrMyObj.is_default) {
        $null = Invoke-ApiJson -Session $custMySession -Method Patch -Path "/api/saved-addresses/$addrMy/default"
    }
} else {
    $addrMy = [string](Invoke-ApiJson -Session $custMySession -Method Post -Path '/api/saved-addresses' -Body @{
        recipient_full_name  = 'Aiman Hakim'
        contact_phone_number = '+60123456789'
        address_line_1       = '18 Jalan Ampang'
        address_line_2       = 'Suite 12-03'
        city_or_town         = 'Kuala Lumpur'
        state_or_province    = 'Wilayah Persekutuan'
        postal_code          = '50450'
        country              = 'MY'
    }).data.id
    $null = Invoke-ApiJson -Session $custMySession -Method Patch -Path "/api/saved-addresses/$addrMy/default"
}

$sgAddrs = @((Invoke-ApiJson -Session $custSgSession -Method Get -Path '/api/saved-addresses').data | Where-Object { $_.country -eq 'SG' })
if ($sgAddrs.Count -gt 0) {
    $addrSgObj = ($sgAddrs | Where-Object { $_.is_default } | Select-Object -First 1)
    if (-not $addrSgObj) { $addrSgObj = $sgAddrs[0] }
    $addrSg = [string]$addrSgObj.id
    if (-not [bool]$addrSgObj.is_default) {
        $null = Invoke-ApiJson -Session $custSgSession -Method Patch -Path "/api/saved-addresses/$addrSg/default"
    }
} else {
    $addrSg = [string](Invoke-ApiJson -Session $custSgSession -Method Post -Path '/api/saved-addresses' -Body @{
        recipient_full_name  = 'Cheryl Tan'
        contact_phone_number = '+6591234567'
        address_line_1       = '10 Marina Boulevard'
        address_line_2       = '#15-02'
        city_or_town         = 'Singapore'
        state_or_province    = 'Central'
        postal_code          = '018983'
        country              = 'SG'
    }).data.id
    $null = Invoke-ApiJson -Session $custSgSession -Method Patch -Path "/api/saved-addresses/$addrSg/default"
}

# Order 1 (MY Customer): Paid via Payment Simulation + Advanced to Processing by Manager
if ([bool]$seedState.sample_orders.order_001.exists) {
    $order1Id = [string]$seedState.sample_orders.order_001.order_id
    $order1PayStatus = [string]$seedState.sample_orders.order_001.payment_status
    $order1Status = [string]$seedState.sample_orders.order_001.order_status
} else {
    $null = Invoke-ApiJson -Session $custMySession -Method Delete -Path '/api/cart/items'
    $null = Invoke-ApiJson -Session $custMySession -Method Post -Path '/api/cart/items' -Body @{ product_id = [int]$createdProducts['DEMO-KB-001']; quantity = 2 }
    $null = Invoke-ApiJson -Session $custMySession -Method Post -Path '/api/cart/items' -Body @{ product_id = [int]$createdProducts['DEMO-MS-002']; quantity = 1 }
    $cart1 = (Invoke-ApiJson -Session $custMySession -Method Get -Path '/api/cart').data
    $pv1 = [ordered]@{}
    foreach ($it in $cart1.items) { $pv1[[string]$it.product_id] = [int]$it.price_version }
    $order1 = (Invoke-ApiJson -Session $custMySession -Method Post -Path '/api/orders/checkout' -Body @{
        shipping_address_id = $addrMy
        idempotency_key     = 'demo-checkout-order-001'
        price_versions      = $pv1
    }).data
    $order1Id = [string]$order1.id
    $order1PayStatus = [string]$order1.payment_status
    $order1Status = [string]$order1.order_status
}
if ($order1PayStatus -ne 'Paid') {
    $attempt1 = (Invoke-ApiJson -Session $custMySession -Method Post -Path "/api/orders/$order1Id/payments" -Body @{
        method          = 'card'
        idempotency_key = 'demo-pay-order-001'
    }).data
    $null = Invoke-ApiJson -Session $custMySession -Method Post -Path "/api/orders/$order1Id/payments/$($attempt1.id)/simulate-success" -Body @{}
}
if ($order1Status -eq 'Pending') {
    $null = Invoke-ApiJson -Session $managerSession -Method Patch -Path "/api/orders/$order1Id/status" -Body @{ status = 'Processing' }
}

# Order 2 (MY Customer): Left Pending & Unpaid for live interview demonstration
if ([bool]$seedState.sample_orders.order_002.exists) {
    $order2Id = [string]$seedState.sample_orders.order_002.order_id
} else {
    $null = Invoke-ApiJson -Session $custMySession -Method Delete -Path '/api/cart/items'
    $null = Invoke-ApiJson -Session $custMySession -Method Post -Path '/api/cart/items' -Body @{ product_id = [int]$createdProducts['DEMO-MON-003']; quantity = 1 }
    $cart2 = (Invoke-ApiJson -Session $custMySession -Method Get -Path '/api/cart').data
    $pv2 = [ordered]@{}
    foreach ($it in $cart2.items) { $pv2[[string]$it.product_id] = [int]$it.price_version }
    $order2 = (Invoke-ApiJson -Session $custMySession -Method Post -Path '/api/orders/checkout' -Body @{
        shipping_address_id = $addrMy
        idempotency_key     = 'demo-checkout-order-002'
        price_versions      = $pv2
    }).data
    $order2Id = [string]$order2.id
}

# Order 3 (SG Customer): Checked out then Cancelled to demonstrate Cancellation Restoration in Transaction History
if ([bool]$seedState.sample_orders.order_003.exists) {
    $order3Id = [string]$seedState.sample_orders.order_003.order_id
    $order3Status = [string]$seedState.sample_orders.order_003.order_status
} else {
    $null = Invoke-ApiJson -Session $custSgSession -Method Delete -Path '/api/cart/items'
    $null = Invoke-ApiJson -Session $custSgSession -Method Post -Path '/api/cart/items' -Body @{ product_id = [int]$createdProducts['DEMO-SSD-005']; quantity = 2 }
    $cart3 = (Invoke-ApiJson -Session $custSgSession -Method Get -Path '/api/cart').data
    $pv3 = [ordered]@{}
    foreach ($it in $cart3.items) { $pv3[[string]$it.product_id] = [int]$it.price_version }
    $order3 = (Invoke-ApiJson -Session $custSgSession -Method Post -Path '/api/orders/checkout' -Body @{
        shipping_address_id = $addrSg
        idempotency_key     = 'demo-checkout-order-003'
        price_versions      = $pv3
    }).data
    $order3Id = [string]$order3.id
    $order3Status = [string]$order3.order_status
}
if ($order3Status -ne 'Cancelled') {
    $null = Invoke-ApiJson -Session $custSgSession -Method Post -Path "/api/orders/$order3Id/cancel" -Body @{
        cancellation_reason = 'Demo sample: customer cancelled order before payment'
    }
}

Write-Host ''
Write-Host 'Demo provisioning completed successfully:' -ForegroundColor Green
Write-Host '  Accounts:   6 (Admin, Manager, Staff, Viewer, Customer MY, Customer SG)'
Write-Host '  Categories: 3 | Products: 6 (with MYR/SGD/USD prices, PNG images, and stock)'
Write-Host "  Orders:     3 (#$order1Id Processing/Paid, #$order2Id Pending/Unpaid, #$order3Id Cancelled/Restored)"
Write-Host "  Credentials saved privately at: $credFile (passwords never printed)"
