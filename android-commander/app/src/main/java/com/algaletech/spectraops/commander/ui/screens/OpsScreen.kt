package com.algaletech.spectraops.commander.ui.screens

import android.provider.OpenableColumns
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Delete
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.unit.dp
import com.algaletech.spectraops.commander.data.SpectraApiClient
import com.algaletech.spectraops.commander.ui.theme.SpectraColors
import kotlinx.coroutines.launch
import org.json.JSONArray
import org.json.JSONObject

private data class ModDef(val key: String, val label: String)

private val ALL_MODULES = listOf(
    ModDef("fleet", "Fleet"),
    ModDef("errors", "Errors"),
    ModDef("tickets", "Tickets"),
    ModDef("releases", "Releases"),
    ModDef("hotfix", "AI Hotfix"),
    ModDef("products", "Products"),
    ModDef("licenses", "Licenses"),
    ModDef("orders", "Orders"),
    ModDef("connections", "Connections"),
    ModDef("briefings", "Briefing"),
    ModDef("agents", "Agents"),
    ModDef("knowledge", "Knowledge"),
    ModDef("finance", "Finance"),
    ModDef("growth", "Growth"),
    ModDef("delivery", "Delivery"),
    ModDef("metrics", "Metrics"),
)

@Composable
fun OpsScreen(api: SpectraApiClient, onRunCommand: (String) -> Unit) {
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    var activeMod by remember { mutableStateOf("fleet") }
    var data by remember { mutableStateOf<JSONObject?>(null) }
    var loading by remember { mutableStateOf(true) }
    var statusMsg by remember { mutableStateOf<String?>(null) }
    var confirmDelete by remember { mutableStateOf<Triple<String, Int, String>?>(null) }

    fun load(mod: String = activeMod) {
        scope.launch {
            loading = true
            statusMsg = null
            runCatching { api.getModule(mod) }
                .onSuccess { data = it }
                .onFailure { statusMsg = it.message }
            loading = false
        }
    }

    fun doDelete(entity: String, id: Int) {
        scope.launch {
            runCatching { api.deleteRecord(entity, id) }
                .onSuccess {
                    statusMsg = "Deleted $entity #$id"
                    load(activeMod)
                }
                .onFailure { statusMsg = "Delete failed: ${it.message}" }
        }
    }

    fun doAction(action: String, payload: JSONObject = JSONObject()) {
        scope.launch {
            runCatching { api.runModuleAction(action, payload) }
                .onSuccess {
                    statusMsg = "Action '$action' completed."
                    load(activeMod)
                }
                .onFailure { statusMsg = "Action failed: ${it.message}" }
        }
    }

    LaunchedEffect(activeMod) { load(activeMod) }

    val vaultFilePicker = rememberLauncherForActivityResult(ActivityResultContracts.OpenDocument()) { uri ->
        if (uri == null) return@rememberLauncherForActivityResult
        scope.launch {
            loading = true
            runCatching {
                var name = "upload.bin"
                context.contentResolver.query(uri, arrayOf(OpenableColumns.DISPLAY_NAME), null, null, null)?.use { c ->
                    if (c.moveToFirst()) name = c.getString(0) ?: name
                }
                val mime = context.contentResolver.getType(uri) ?: "application/octet-stream"
                val bytes = context.contentResolver.openInputStream(uri)?.use { it.readBytes() }
                    ?: throw IllegalStateException("Cannot read selected file.")
                api.uploadDocumentAndLearn(name, mime, bytes, "Index and store in Active Memory Bank", 0)
            }.onSuccess {
                statusMsg = "Uploaded & learned file into Knowledge / Cloud Vault."
                load("knowledge")
            }.onFailure {
                statusMsg = "Upload failed: ${it.message}"
            }
            loading = false
        }
    }

    if (confirmDelete != null) {
        val (ent, recId, label) = confirmDelete!!
        AlertDialog(
            onDismissRequest = { confirmDelete = null },
            title = { Text("Confirm Delete") },
            text = { Text("Permanently delete $label?") },
            confirmButton = {
                Button(
                    onClick = { confirmDelete = null; doDelete(ent, recId) },
                    colors = ButtonDefaults.buttonColors(containerColor = SpectraColors.Rose)
                ) { Text("Delete") }
            },
            dismissButton = {
                TextButton(onClick = { confirmDelete = null }) { Text("Cancel") }
            }
        )
    }

    val listItems: List<Pair<JSONObject, String?>> = remember(data, activeMod) {
        val d = data ?: return@remember emptyList()
        when (activeMod) {
            "knowledge" -> buildList {
                val mem = d.optJSONArray("memories") ?: JSONArray()
                for (i in 0 until mem.length()) mem.optJSONObject(i)?.let { add(it to "memory") }
                val files = d.optJSONArray("files") ?: JSONArray()
                for (i in 0 until files.length()) files.optJSONObject(i)?.let { add(it to "file") }
            }
            "finance" -> buildList {
                val inv = d.optJSONArray("invoices") ?: JSONArray()
                for (i in 0 until inv.length()) inv.optJSONObject(i)?.let { add(it to null) }
            }
            "growth" -> buildList {
                val leads = d.optJSONArray("leads") ?: JSONArray()
                for (i in 0 until leads.length()) leads.optJSONObject(i)?.let { add(it to null) }
            }
            "delivery" -> buildList {
                val proj = d.optJSONArray("projects") ?: JSONArray()
                for (i in 0 until proj.length()) proj.optJSONObject(i)?.let { add(it to null) }
            }
            "connections" -> buildList {
                val soc = d.optJSONArray("social") ?: JSONArray()
                for (i in 0 until soc.length()) soc.optJSONObject(i)?.let { add(it to "social_account") }
                val br = d.optJSONArray("bridges") ?: JSONArray()
                for (i in 0 until br.length()) br.optJSONObject(i)?.let { add(it to null) }
            }
            "metrics" -> buildList {
                val runs = d.optJSONArray("runs") ?: JSONArray()
                for (i in 0 until runs.length()) runs.optJSONObject(i)?.let { add(it to null) }
            }
            else -> buildList {
                val ent = when (activeMod) {
                    "fleet" -> "deployment"
                    "errors" -> "error"
                    "tickets" -> "ticket"
                    "releases" -> "release"
                    "hotfix" -> "hotfix"
                    "products" -> "product"
                    "licenses" -> "license"
                    "orders" -> "order"
                    else -> null
                }
                val arr = d.optJSONArray("items") ?: JSONArray()
                for (i in 0 until arr.length()) arr.optJSONObject(i)?.let { add(it to ent) }
            }
        }
    }

    Column(modifier = Modifier.fillMaxSize().padding(12.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
        Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween, verticalAlignment = Alignment.CenterVertically) {
            Text("SpectraOps Modules", style = MaterialTheme.typography.titleMedium, color = SpectraColors.Cyan)
            TextButton(onClick = { load(activeMod) }) { Text("Refresh") }
        }

        Row(modifier = Modifier.fillMaxWidth().horizontalScroll(rememberScrollState()), horizontalArrangement = Arrangement.spacedBy(6.dp)) {
            ALL_MODULES.forEach { m ->
                FilterChip(
                    selected = activeMod == m.key,
                    onClick = { activeMod = m.key },
                    label = { Text(m.label) }
                )
            }
        }

        Row(modifier = Modifier.fillMaxWidth().horizontalScroll(rememberScrollState()), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            when (activeMod) {
                "briefings" -> Button(onClick = { doAction("trigger_briefing") }) { Text("Generate Briefing") }
                "knowledge" -> Button(onClick = { vaultFilePicker.launch(arrayOf("*/*")) }) { Text("Browse Storage & Upload") }
                "finance" -> Button(onClick = { doAction("run_collections") }) { Text("Run Collections Sweep") }
                "growth" -> Button(onClick = { doAction("sync_social") }) { Text("Sync Social & Leads") }
                "errors" -> OutlinedButton(onClick = { onRunCommand("Clean up resolved error logs and summarize open errors.") }) { Text("Friday: Purge Resolved") }
                "tickets" -> OutlinedButton(onClick = { onRunCommand("Summarize open tickets and clean up resolved tickets.") }) { Text("Friday: Triage Tickets") }
                "connections" -> OutlinedButton(onClick = { onRunCommand("Check channel readiness for info@algaletech.com and all social channels.") }) { Text("Friday: Check Readiness") }
                "hotfix" -> OutlinedButton(onClick = { onRunCommand("Trigger an AI Hotfix scan for the latest open error.") }) { Text("Friday: Scan Latest Error") }
                "licenses" -> OutlinedButton(onClick = { onRunCommand("Check expiring client licenses and heartbeats.") }) { Text("Friday: Audit Licenses") }
            }
        }

        if (loading) LinearProgressIndicator(modifier = Modifier.fillMaxWidth())
        if (statusMsg != null) Text(statusMsg!!, color = SpectraColors.Emerald, style = MaterialTheme.typography.bodySmall)

        LazyColumn(modifier = Modifier.weight(1f).fillMaxWidth(), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            if (activeMod == "metrics" && data?.optJSONObject("pulse") != null) {
                item {
                    val p = data!!.getJSONObject("pulse")
                    Card(colors = CardDefaults.cardColors(containerColor = SpectraColors.SlateSurface), modifier = Modifier.fillMaxWidth()) {
                        Column(modifier = Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                            Text("Executive Pulse", color = SpectraColors.Cyan, style = MaterialTheme.typography.labelLarge)
                            Text("Deployments: ${p.optInt("deployments_online")}/${p.optInt("deployments_total")} · Open Errors: ${p.optInt("open_errors")}")
                            Text("Pending Approvals: ${p.optInt("pending_approvals")} · Expiring Licenses (7d): ${p.optInt("expiring_licenses_7d")}")
                            Text("Today Tokens: ${p.optInt("today_tokens")} · Memories: ${p.optInt("memory_count")}", color = SpectraColors.TextMuted)
                        }
                    }
                }
            }

            if (!loading && listItems.isEmpty() && activeMod != "metrics") {
                item { Text("No records in $activeMod.", color = SpectraColors.TextMuted) }
            }

            items(listItems) { (obj, delEntity) ->
                val id = obj.optInt("id", 0)
                val title = obj.optString("client_name")
                    .ifBlank { obj.optString("subject") }
                    .ifBlank { obj.optString("error_message") }
                    .ifBlank { obj.optString("account_name") }
                    .ifBlank { obj.optString("display_name") }
                    .ifBlank { obj.optString("entity_key") }
                    .ifBlank { obj.optString("original_name") }
                    .ifBlank { obj.optString("product_name") }
                    .ifBlank { obj.optString("order_number") }
                    .ifBlank { obj.optString("license_key") }
                    .ifBlank { obj.optString("briefing_date") }
                    .ifBlank { obj.optString("name") }
                    .ifBlank { obj.optString("invoice_number") }
                    .ifBlank { obj.optString("lead_name") }
                    .ifBlank { obj.optString("project_code") }
                    .ifBlank { "#$id" }
                val sub = listOf(
                    obj.optString("status"),
                    obj.optString("platform"),
                    obj.optString("version"),
                    obj.optString("deployment_domain"),
                    obj.optString("summary"),
                    obj.optString("model"),
                    obj.optString("priority"),
                    obj.optString("amount")
                ).filter { it.isNotBlank() }.take(3).joinToString(" · ")

                Card(colors = CardDefaults.cardColors(containerColor = SpectraColors.SlateSurface), modifier = Modifier.fillMaxWidth()) {
                    Row(modifier = Modifier.padding(12.dp).fillMaxWidth(), verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.SpaceBetween) {
                        Column(modifier = Modifier.weight(1f)) {
                            Text(title, style = MaterialTheme.typography.titleSmall, maxLines = 2)
                            if (sub.isNotBlank()) Text(sub, style = MaterialTheme.typography.bodySmall, color = SpectraColors.TextMuted, maxLines = 2)
                        }
                        Row(horizontalArrangement = Arrangement.spacedBy(4.dp)) {
                            if (activeMod == "agents" && id > 0) {
                                TextButton(onClick = { doAction("toggle_agent", JSONObject().apply { put("id", id) }) }) { Text("Toggle") }
                            } else if (activeMod == "tickets" && id > 0) {
                                TextButton(onClick = { doAction("resolve_ticket", JSONObject().apply { put("id", id); put("status", "resolved") }) }) { Text("Resolve") }
                            } else if (activeMod == "errors" && id > 0) {
                                TextButton(onClick = { doAction("resolve_error", JSONObject().apply { put("id", id) }) }) { Text("Resolve") }
                            }
                            if (delEntity != null && id > 0) {
                                IconButton(onClick = { confirmDelete = Triple(delEntity, id, "$delEntity #$id ($title)") }) {
                                    Icon(Icons.Default.Delete, contentDescription = "Delete", tint = SpectraColors.Rose)
                                }
                            }
                        }
                    }
                }
            }
        }
    }
}
