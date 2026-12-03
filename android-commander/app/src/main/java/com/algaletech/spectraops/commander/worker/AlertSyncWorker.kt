package com.algaletech.spectraops.commander.worker

import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.os.Build
import androidx.core.app.NotificationCompat
import androidx.work.CoroutineWorker
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import com.algaletech.spectraops.commander.MainActivity
import com.algaletech.spectraops.commander.data.SpectraApiClient
import com.algaletech.spectraops.commander.data.TokenStore
import java.util.concurrent.TimeUnit

class AlertSyncWorker(
    appContext: Context,
    params: WorkerParameters
) : CoroutineWorker(appContext, params) {

    override suspend fun doWork(): Result {
        val store = TokenStore(applicationContext)
        if (!store.isPaired()) return Result.success()

        return try {
            val api = SpectraApiClient(store)
            val alerts = api.pollAlerts(store.lastAlertId)
            if (alerts.isNotEmpty()) {
                ensureChannel()
                val mgr = applicationContext.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
                alerts.forEach { a ->
                    val intent = Intent(applicationContext, MainActivity::class.java).apply {
                        flags = Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP
                        putExtra("target_screen", a.screen)
                    }
                    val pi = PendingIntent.getActivity(
                        applicationContext,
                        a.id,
                        intent,
                        PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
                    )
                    val notif = NotificationCompat.Builder(applicationContext, CHANNEL_ID)
                        .setSmallIcon(android.R.drawable.ic_dialog_info)
                        .setContentTitle(a.title)
                        .setContentText(a.body)
                        .setPriority(if (a.severity == "critical") NotificationCompat.PRIORITY_HIGH else NotificationCompat.PRIORITY_DEFAULT)
                        .setContentIntent(pi)
                        .setAutoCancel(true)
                        .build()
                    mgr.notify(a.id, notif)
                }
                store.lastAlertId = alerts.maxOf { it.id }
            }
            Result.success()
        } catch (_: Throwable) {
            Result.retry()
        }
    }

    private fun ensureChannel() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val mgr = applicationContext.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
            val ch = NotificationChannel(CHANNEL_ID, "SpectraOps Alerts", NotificationManager.IMPORTANCE_HIGH)
            mgr.createNotificationChannel(ch)
        }
    }

    companion object {
        private const val CHANNEL_ID = "spectraops_alerts"
        private const val WORK_NAME = "spectraops_alert_poll"

        fun schedule(context: Context) {
            val req = PeriodicWorkRequestBuilder<AlertSyncWorker>(15, TimeUnit.MINUTES).build()
            WorkManager.getInstance(context).enqueueUniquePeriodicWork(
                WORK_NAME,
                ExistingPeriodicWorkPolicy.KEEP,
                req
            )
        }
    }
}
