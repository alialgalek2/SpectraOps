package com.algaletech.spectraops.commander

import android.content.Intent
import android.os.Bundle
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.padding
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Build
import androidx.compose.material.icons.filled.CheckCircle
import androidx.compose.material.icons.filled.Dashboard
import androidx.compose.material.icons.filled.Terminal
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import com.algaletech.spectraops.commander.data.SpectraApiClient
import com.algaletech.spectraops.commander.data.TokenStore
import com.algaletech.spectraops.commander.ui.screens.ApprovalsScreen
import com.algaletech.spectraops.commander.ui.screens.CommanderScreen
import com.algaletech.spectraops.commander.ui.screens.OpsScreen
import com.algaletech.spectraops.commander.ui.screens.PairScreen
import com.algaletech.spectraops.commander.ui.screens.PulseScreen
import com.algaletech.spectraops.commander.ui.theme.SpectraOpsTheme
import com.algaletech.spectraops.commander.worker.AlertSyncWorker

class MainActivity : ComponentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val store = TokenStore(this)
        handleIncomingIntent(intent, store)
        if (store.isPaired()) {
            AlertSyncWorker.schedule(this)
        }

        setContent {
            SpectraOpsTheme {
                val api = remember { SpectraApiClient(store) }
                var paired by remember { mutableStateOf(store.isPaired()) }
                var tab by remember { mutableIntStateOf(0) }
                var pendingOpsPrompt by remember { mutableStateOf<String?>(null) }

                if (!paired) {
                    Surface {
                        PairScreen(store = store, api = api, onPaired = {
                            AlertSyncWorker.schedule(this)
                            paired = true
                        })
                    }
                } else {
                    Scaffold(
                        bottomBar = {
                            NavigationBar {
                                NavigationBarItem(
                                    selected = tab == 0,
                                    onClick = { tab = 0 },
                                    icon = { Icon(Icons.Default.Terminal, contentDescription = null) },
                                    label = { Text("Commander") }
                                )
                                NavigationBarItem(
                                    selected = tab == 1,
                                    onClick = { tab = 1 },
                                    icon = { Icon(Icons.Default.Build, contentDescription = null) },
                                    label = { Text("Ops") }
                                )
                                NavigationBarItem(
                                    selected = tab == 2,
                                    onClick = { tab = 2 },
                                    icon = { Icon(Icons.Default.CheckCircle, contentDescription = null) },
                                    label = { Text("Approvals") }
                                )
                                NavigationBarItem(
                                    selected = tab == 3,
                                    onClick = { tab = 3 },
                                    icon = { Icon(Icons.Default.Dashboard, contentDescription = null) },
                                    label = { Text("Pulse") }
                                )
                            }
                        }
                    ) { pad ->
                        Box(modifier = Modifier.padding(pad)) {
                            when (tab) {
                                0 -> CommanderScreen(store, api, initialPrompt = pendingOpsPrompt, onPromptConsumed = { pendingOpsPrompt = null })
                                1 -> OpsScreen(api, onRunCommand = { prompt -> pendingOpsPrompt = prompt; tab = 0 })
                                2 -> ApprovalsScreen(api)
                                else -> PulseScreen(api, onUnpair = { store.clear(); paired = false })
                            }
                        }
                    }
                }
            }
        }
    }

    private fun handleIncomingIntent(intent: Intent?, store: TokenStore) {
        val data = intent?.data ?: return
        store.saveFromDeepLink(data)
    }
}
