package com.algaletech.spectraops.commander.ui.screens

import android.Manifest
import android.content.pm.PackageManager
import android.net.Uri
import android.view.ViewGroup
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.camera.core.CameraSelector
import androidx.camera.core.ImageAnalysis
import androidx.camera.core.Preview
import androidx.camera.lifecycle.ProcessCameraProvider
import androidx.camera.view.PreviewView
import androidx.compose.foundation.layout.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalLifecycleOwner
import androidx.compose.ui.unit.dp
import androidx.compose.ui.viewinterop.AndroidView
import androidx.core.content.ContextCompat
import com.algaletech.spectraops.commander.data.SpectraApiClient
import com.algaletech.spectraops.commander.data.TokenStore
import com.algaletech.spectraops.commander.ui.theme.SpectraColors
import com.google.mlkit.vision.barcode.BarcodeScanning
import com.google.mlkit.vision.common.InputImage
import kotlinx.coroutines.launch
import java.util.concurrent.Executors

@Composable
fun PairScreen(store: TokenStore, api: SpectraApiClient, onPaired: () -> Unit) {
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    var host by remember { mutableStateOf(store.hostUrl.ifBlank { "https://spectraops.algaletech.com/public" }) }
    var token by remember { mutableStateOf("") }
    var status by remember { mutableStateOf<String?>(null) }
    var busy by remember { mutableStateOf(false) }
    var scanning by remember { mutableStateOf(false) }

    fun connectWith(h: String, t: String) {
        scope.launch {
            busy = true
            status = null
            try {
                store.hostUrl = h
                store.bearerToken = t
                api.handshake()
                onPaired()
            } catch (e: Throwable) {
                store.clear()
                status = "Pairing failed: ${e.message}"
            } finally {
                busy = false
            }
        }
    }

    val camPermLauncher = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { granted ->
        if (granted) scanning = true else status = "Camera permission required for QR scan."
    }
    val qrFileLauncher = rememberLauncherForActivityResult(ActivityResultContracts.OpenDocument()) { uri ->
        if (uri == null) return@rememberLauncherForActivityResult
        busy = true
        status = null
        val mime = context.contentResolver.getType(uri).orEmpty()
        if (mime.startsWith("image/") && !mime.contains("svg")) {
            val scanner = BarcodeScanning.getClient()
            runCatching { InputImage.fromFilePath(context, uri) }
                .onSuccess { img ->
                    scanner.process(img)
                        .addOnSuccessListener { codes ->
                            val raw = codes.firstOrNull { it.rawValue?.startsWith("spectraops://pair") == true }?.rawValue
                                ?: codes.firstOrNull()?.rawValue
                            val parsed = raw?.let { runCatching { Uri.parse(it) }.getOrNull() }
                            if (parsed != null && store.saveFromDeepLink(parsed)) {
                                connectWith(store.hostUrl, store.bearerToken)
                            } else {
                                busy = false
                                status = "No valid SpectraOps pairing QR code found in image."
                            }
                        }
                        .addOnFailureListener {
                            busy = false
                            status = "Failed to decode QR image: ${it.message}"
                        }
                }
                .onFailure {
                    busy = false
                    status = "Failed to open image: ${it.message}"
                }
        } else {
            val txt = runCatching { context.contentResolver.openInputStream(uri)?.bufferedReader()?.use { it.readText() } }.getOrNull().orEmpty()
            val match = Regex("spectraops://pair[^\\s\"'<>]+").find(txt)?.value
            val parsed = match?.let { runCatching { Uri.parse(it) }.getOrNull() }
            if (parsed != null && store.saveFromDeepLink(parsed)) {
                connectWith(store.hostUrl, store.bearerToken)
            } else {
                busy = false
                status = "No spectraops://pair link found in selected file."
            }
        }
    }

    Column(
        modifier = Modifier.fillMaxSize().padding(20.dp),
        verticalArrangement = Arrangement.spacedBy(14.dp)
    ) {
        Text("Friday · SpectraOps", style = MaterialTheme.typography.headlineSmall, color = SpectraColors.Cyan)
        Text("Scan the pairing QR code from SpectraOps -> Mobile App, or enter your server URL & bearer token.", color = SpectraColors.TextMuted)

        if (scanning) {
            QrCameraScanner(
                onScanned = { raw ->
                    val uri = runCatching { Uri.parse(raw) }.getOrNull()
                    if (uri != null && store.saveFromDeepLink(uri)) {
                        scanning = false
                        connectWith(store.hostUrl, store.bearerToken)
                    }
                },
                modifier = Modifier.fillMaxWidth().height(240.dp)
            )
            OutlinedButton(onClick = { scanning = false }, modifier = Modifier.fillMaxWidth()) {
                Text("Close Scanner")
            }
        } else {
            Button(
                onClick = {
                    val ok = ContextCompat.checkSelfPermission(context, Manifest.permission.CAMERA) == PackageManager.PERMISSION_GRANTED
                    if (ok) scanning = true else camPermLauncher.launch(Manifest.permission.CAMERA)
                },
                modifier = Modifier.fillMaxWidth()
            ) {
                Text("Scan Pairing QR from SpectraOps")
            }
            OutlinedButton(
                onClick = { qrFileLauncher.launch(arrayOf("image/*", "text/plain", "application/json", "*/*")) },
                enabled = !busy,
                modifier = Modifier.fillMaxWidth()
            ) {
                Text("Upload Pairing QR Image / File from Storage")
            }
        }

        HorizontalDivider(color = SpectraColors.BorderLine)

        OutlinedTextField(
            value = host,
            onValueChange = { host = it },
            label = { Text("SpectraOps Base URL") },
            singleLine = true,
            modifier = Modifier.fillMaxWidth()
        )
        OutlinedTextField(
            value = token,
            onValueChange = { token = it },
            label = { Text("Device Bearer Token (spc_mob_...)") },
            singleLine = true,
            modifier = Modifier.fillMaxWidth()
        )

        if (status != null) {
            Text(status!!, color = SpectraColors.Rose, style = MaterialTheme.typography.bodySmall)
        }

        Button(
            onClick = {
                val trimmed = token.trim()
                val deep = if (trimmed.startsWith("spectraops://pair")) runCatching { Uri.parse(trimmed) }.getOrNull() else null
                if (deep != null && store.saveFromDeepLink(deep)) {
                    connectWith(store.hostUrl, store.bearerToken)
                } else {
                    connectWith(host, trimmed)
                }
            },
            enabled = !busy && ((host.isNotBlank() && token.isNotBlank()) || token.trim().startsWith("spectraops://pair")),
            modifier = Modifier.fillMaxWidth()
        ) {
            Text(if (busy) "Connecting…" else "Connect Device")
        }
    }
}

@androidx.annotation.OptIn(androidx.camera.core.ExperimentalGetImage::class)
@Composable
private fun QrCameraScanner(onScanned: (String) -> Unit, modifier: Modifier = Modifier) {
    val context = LocalContext.current
    val lifecycleOwner = LocalLifecycleOwner.current
    val executor = remember { Executors.newSingleThreadExecutor() }
    val scanner = remember { BarcodeScanning.getClient() }
    var handled by remember { mutableStateOf(false) }

    AndroidView(
        factory = { ctx ->
            val previewView = PreviewView(ctx).apply {
                layoutParams = ViewGroup.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
            }
            val future = ProcessCameraProvider.getInstance(ctx)
            future.addListener({
                val provider = future.get()
                val preview = Preview.Builder().build().also { it.setSurfaceProvider(previewView.surfaceProvider) }
                val analysis = ImageAnalysis.Builder()
                    .setBackpressureStrategy(ImageAnalysis.STRATEGY_KEEP_ONLY_LATEST)
                    .build()
                analysis.setAnalyzer(executor) { proxy ->
                    val img = proxy.image
                    if (img != null && !handled) {
                        val input = InputImage.fromMediaImage(img, proxy.imageInfo.rotationDegrees)
                        scanner.process(input)
                            .addOnSuccessListener { codes ->
                                val raw = codes.firstOrNull()?.rawValue
                                if (!raw.isNullOrBlank() && raw.startsWith("spectraops://pair") && !handled) {
                                    handled = true
                                    onScanned(raw)
                                }
                            }
                            .addOnCompleteListener { proxy.close() }
                    } else {
                        proxy.close()
                    }
                }
                provider.unbindAll()
                provider.bindToLifecycle(lifecycleOwner, CameraSelector.DEFAULT_BACK_CAMERA, preview, analysis)
            }, ContextCompat.getMainExecutor(ctx))
            previewView
        },
        modifier = modifier
    )
}
