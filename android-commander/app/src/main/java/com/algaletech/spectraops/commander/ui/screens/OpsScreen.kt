package com.algaletech.spectraops.commander.ui.screens

import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import com.algaletech.spectraops.commander.data.SpectraApiClient
import com.algaletech.spectraops.commander.ui.theme.SpectraColors
import kotlinx.coroutines.launch
import org.json.JSONArray
import org.json.JSONObject

@Composable
fun OpsScreen(api: SpectraApiClient, onRunCommand: (String) -> Unit) {
    val scope = rememberCoroutineScope()
    var caps by remember { mutableStateOf<JSONObject?>(null) }
    var loading by remember { mutableStateOf(true) }
    var statusMsg by remember { mutableStateOf<String?>(null) }
    var subModule by remember { mutableIntStateOf(0) } // 0=Licenses, 1=OTA & Hotfix, 2=Routines & Channels

    fun load() {
        scope.launch {
            loading = true
            runCatching { api.getCapabilities() }
                .onSuccess { caps = it }
                .onFailure { statusMsg = it.message }
            loading = false
        }
    }

    LaunchedEffect(Unit) { load() }

    val deps = caps?.optJSONArray("deployments") ?: JSONArray()
    val wfs = caps?.optJSONArray("workflows") ?: JSONArray()
    val tools = caps?.optJSONArray("tools") ?: JSONArray()

    LazyColumn(
        modifier = Modifier.fillMaxSize().padding(14.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp)
    ) {
        item {
            Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween) {
                Text("Ops & Admin Modules", style = MaterialTheme.typography.titleMedium, color = SpectraColors.Cyan)
                TextButton(onClick = { load() }) { Text("Refresh") }
            }
            Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                FilterChip(selected = subModule == 0, onClick = { subModule = 0 }, label = { Text("Licenses") })
                FilterChip(selected = subModule == 1, onClick = { subModule = 1 }, label = { Text("OTA & Hotfix") })
                FilterChip(selected = subModule == 2, onClick = { subModule = 2 }, label = { Text("Routines") })
            }
            if (loading) LinearProgressIndicator(modifier = Modifier.fillMaxWidth())
            if (statusMsg != null) Text(statusMsg!!, color = SpectraColors.Rose, style = MaterialTheme.typography.bodySmall)
        }

        item {
            when (subModule) {
                0 -> OpsSectionCard("Licenses & Leases") {
                    OpsActionRow("Check Client Heartbeats") { onRunCommand("Inspect fleet deployments and summarize offline or unhealthy clients.") }
                    OpsActionRow("Inspect Expiring Licenses") { onRunCommand("Check all client licenses expiring soon and open receivables.") }
                    OpsActionRow("Extend / Suspend License (Guarded)") { onRunCommand("List active client licenses and ask which license ID to extend or suspend.") }
                }
                1 -> OpsSectionCard("OTA Releases & AI Hotfix") {
                    OpsActionRow("Inspect Open Fleet Errors") { onRunCommand("Inspect open fleet error logs and recommend AI Hotfix scans.") }
                    OpsActionRow("Trigger AI Hotfix Scan") { onRunCommand("Trigger an AI Hotfix diagnostic scan for the latest open fleet error.") }
                    OpsActionRow("Stage OTA Release (Guarded)") { onRunCommand("List deployments eligible for an OTA release and stage one for my confirmation.") }
                }
                else -> OpsSectionCard("Routines, Security & Channels") {
                    OpsActionRow("Run Morning Command") { onRunCommand("Run the morning-command routine and summarize.") }
                    OpsActionRow("Run Full Security Patrol") { onRunCommand("Run the full-security-patrol routine across all company domains.") }
                    OpsActionRow("Check info@algaletech.com Inbox") { onRunCommand("Check corporate inbox for unread inquiries and summarize.") }
                    OpsActionRow("Sync Social & Leads") { onRunCommand("Sync social media engagement and list recent marketing leads.") }
                    OpsActionRow("List Cloud Vault Files") { onRunCommand("List uploaded files in the Commander cloud vault.") }
                }
            }
        }

        item {
            Text(
                "Live Capabilities: ${tools.length()} Tools · ${deps.length()} Deployments · ${wfs.length()} Workflows",
                style = MaterialTheme.typography.labelMedium,
                color = SpectraColors.Emerald
            )
        }

        items((0 until deps.length()).toList()) { idx ->
            val d = deps.optJSONObject(idx) ?: return@items
            Card(colors = CardDefaults.cardColors(containerColor = SpectraColors.SlateSurface), modifier = Modifier.fillMaxWidth()) {
                Row(modifier = Modifier.padding(12.dp).fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween) {
                    Column(modifier = Modifier.weight(1f)) {
                        Text(d.optString("client_name"), style = MaterialTheme.typography.titleSmall)
                        Text("${d.optString("domain")} · v${d.optString("current_version")}", style = MaterialTheme.typography.bodySmall, color = SpectraColors.TextMuted)
                    }
                    Text(d.optString("status"), color = if (d.optString("status") == "healthy") SpectraColors.Emerald else SpectraColors.Amber)
                }
            }
        }
    }
}

@Composable
private fun OpsSectionCard(title: String, content: @Composable ColumnScope.() -> Unit) {
    Card(colors = CardDefaults.cardColors(containerColor = SpectraColors.SlateSurface), modifier = Modifier.fillMaxWidth()) {
        Column(modifier = Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Text(title, style = MaterialTheme.typography.labelLarge, color = SpectraColors.Cyan)
            content()
        }
    }
}

@Composable
private fun OpsActionRow(label: String, onClick: () -> Unit) {
    OutlinedButton(onClick = onClick, modifier = Modifier.fillMaxWidth()) {
        Text(label)
    }
}
