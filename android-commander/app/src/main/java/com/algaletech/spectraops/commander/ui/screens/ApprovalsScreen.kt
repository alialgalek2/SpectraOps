package com.algaletech.spectraops.commander.ui.screens

import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.dp
import com.algaletech.spectraops.commander.data.ApprovalItem
import com.algaletech.spectraops.commander.data.SpectraApiClient
import com.algaletech.spectraops.commander.ui.theme.SpectraColors
import kotlinx.coroutines.launch

@Composable
fun ApprovalsScreen(api: SpectraApiClient) {
    val scope = rememberCoroutineScope()
    var items by remember { mutableStateOf<List<ApprovalItem>>(emptyList()) }
    var loading by remember { mutableStateOf(true) }
    var error by remember { mutableStateOf<String?>(null) }

    fun reload() {
        scope.launch {
            loading = true
            error = null
            runCatching { api.listApprovals() }
                .onSuccess { items = it }
                .onFailure { error = it.message }
            loading = false
        }
    }

    LaunchedEffect(Unit) { reload() }

    Column(modifier = Modifier.fillMaxSize().padding(12.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
        Row(modifier = Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween) {
            Text("Pending Approvals (${items.size})", style = MaterialTheme.typography.titleMedium, color = SpectraColors.Cyan)
            TextButton(onClick = { reload() }) { Text("Refresh") }
        }

        if (error != null) Text(error!!, color = SpectraColors.Rose)
        if (loading) LinearProgressIndicator(modifier = Modifier.fillMaxWidth())

        LazyColumn(verticalArrangement = Arrangement.spacedBy(10.dp)) {
            items(items, key = { it.id }) { ap ->
                Card(colors = CardDefaults.cardColors(containerColor = SpectraColors.SlateSurface), modifier = Modifier.fillMaxWidth()) {
                    Column(modifier = Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                        Text("${ap.agentName} · ${ap.actionType} (${ap.riskLevel})", style = MaterialTheme.typography.labelSmall, color = SpectraColors.Amber)
                        Text(ap.subject, style = MaterialTheme.typography.titleSmall)
                        if (ap.recipient.isNotBlank()) Text("To: ${ap.recipient}", style = MaterialTheme.typography.bodySmall, color = SpectraColors.TextMuted)
                        Text(ap.draft.take(280), style = MaterialTheme.typography.bodySmall, color = SpectraColors.TextPrimary)
                        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                            Button(onClick = {
                                scope.launch {
                                    runCatching { api.decideApproval(ap.id, "approved"); reload() }
                                }
                            }) { Text("Approve") }
                            OutlinedButton(onClick = {
                                scope.launch {
                                    runCatching { api.decideApproval(ap.id, "rejected"); reload() }
                                }
                            }) { Text("Reject", color = SpectraColors.Rose) }
                        }
                    }
                }
            }
        }
    }
}
