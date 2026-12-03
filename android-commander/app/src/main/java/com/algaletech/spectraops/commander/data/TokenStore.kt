package com.algaletech.spectraops.commander.data

import android.content.Context
import android.content.SharedPreferences
import android.net.Uri
import androidx.security.crypto.EncryptedSharedPreferences
import androidx.security.crypto.MasterKey

class TokenStore(context: Context) {
    private val prefs: SharedPreferences

    init {
        val masterKey = MasterKey.Builder(context)
            .setKeyScheme(MasterKey.KeyScheme.AES256_GCM)
            .build()
        prefs = EncryptedSharedPreferences.create(
            context,
            "spectraops_commander_prefs",
            masterKey,
            EncryptedSharedPreferences.PrefKeyEncryptionScheme.AES256_SIV,
            EncryptedSharedPreferences.PrefValueEncryptionScheme.AES256_GCM
        )
    }

    var hostUrl: String
        get() = prefs.getString("host_url", "") ?: ""
        set(value) = prefs.edit().putString("host_url", value.trim().trimEnd('/')).apply()

    var bearerToken: String
        get() = prefs.getString("bearer_token", "") ?: ""
        set(value) = prefs.edit().putString("bearer_token", value.trim()).apply()

    var deviceName: String
        get() = prefs.getString("device_name", "Android Commander") ?: "Android Commander"
        set(value) = prefs.edit().putString("device_name", value.trim()).apply()

    var activeBrain: String
        get() = prefs.getString("active_brain", "openai/gpt-oss-120b") ?: "openai/gpt-oss-120b"
        set(value) = prefs.edit().putString("active_brain", value).apply()

    var lastAlertId: Int
        get() = prefs.getInt("last_alert_id", 0)
        set(value) = prefs.edit().putInt("last_alert_id", value).apply()

    fun isPaired(): Boolean = hostUrl.isNotBlank() && bearerToken.isNotBlank()

    fun saveFromDeepLink(uri: Uri): Boolean {
        if (uri.scheme != "spectraops" || uri.host != "pair") return false
        val host = uri.getQueryParameter("host")?.trim()?.trimEnd('/') ?: return false
        val token = uri.getQueryParameter("token")?.trim() ?: return false
        val device = uri.getQueryParameter("device")?.trim().orEmpty()
        if (host.isEmpty() || token.isEmpty()) return false
        hostUrl = host
        bearerToken = token
        if (device.isNotEmpty()) deviceName = device
        return true
    }

    fun clear() {
        prefs.edit().clear().apply()
    }
}
