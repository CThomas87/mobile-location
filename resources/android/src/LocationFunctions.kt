package com.nativephp.plugins.mobile_location

import android.Manifest
import android.content.Context
import android.content.pm.PackageManager
import android.location.Location
import android.location.LocationManager
import android.os.Handler
import android.os.Looper
import androidx.core.app.ActivityCompat
import androidx.core.content.ContextCompat
import androidx.fragment.app.FragmentActivity
import com.google.android.gms.location.FusedLocationProviderClient
import com.google.android.gms.location.LocationCallback
import com.google.android.gms.location.LocationRequest
import com.google.android.gms.location.LocationResult
import com.google.android.gms.location.LocationServices
import com.google.android.gms.location.Priority
import com.nativephp.mobile.bridge.BridgeFunction
import com.nativephp.mobile.bridge.BridgeResponse
import com.nativephp.mobile.utils.NativeActionCoordinator
import org.json.JSONObject
import kotlin.math.asin
import kotlin.math.cos
import kotlin.math.pow
import kotlin.math.sin
import kotlin.math.sqrt

object LocationFunctions {
    private const val LOCATION_PERMISSION_REQUEST_CODE = 4101

    private const val EVENT_POSITION = "Native\\Mobile\\Events\\Location\\PositionUpdated"
    private const val EVENT_ENTER = "Native\\Mobile\\Events\\Location\\GeofenceEntered"
    private const val EVENT_EXIT = "Native\\Mobile\\Events\\Location\\GeofenceExited"
    private const val EVENT_INSIDE = "Native\\Mobile\\Events\\Location\\GeofenceInside"
    private const val EVENT_PROVIDER = "Native\\Mobile\\Events\\Location\\ProviderStatusChanged"
    private const val EVENT_DATASET = "Native\\Mobile\\Events\\Location\\GeofenceDatasetUpdated"

    private data class Geofence(
        val id: String,
        val name: String,
        val lat: Double,
        val lon: Double,
        val radius: Double,
        val group: String? = null,
    )

    private val geofences = linkedMapOf<String, Geofence>()
    private val insideState = linkedMapOf<String, Boolean>()

    private var activeSessionId: String? = null
    private var profile: String = "balanced"
    private var datasetVersion: String = "v1"
    private var emitInsideHeartbeat: Boolean = false
    private var fusedLocationClient: FusedLocationProviderClient? = null
    private var locationCallback: LocationCallback? = null
    private var lastKnownLocation: Location? = null

    private fun asString(value: Any?, fallback: String = ""): String {
        val candidate = (value as? String)?.trim().orEmpty()
        return if (candidate.isEmpty()) fallback else candidate
    }

    private fun asBoolean(value: Any?, fallback: Boolean): Boolean {
        return when (value) {
            is Boolean -> value
            is Number -> value.toInt() != 0
            is String -> when (value.trim().lowercase()) {
                "1", "true", "yes", "on" -> true
                "0", "false", "no", "off" -> false
                else -> fallback
            }
            else -> fallback
        }
    }

    private fun asDouble(value: Any?, fallback: Double? = null): Double? {
        return when (value) {
            is Number -> value.toDouble()
            is String -> value.toDoubleOrNull() ?: fallback
            else -> fallback
        }
    }

    private fun dispatchEvent(activity: FragmentActivity, event: String, payload: Map<String, Any>) {
        val action = {
            NativeActionCoordinator.dispatchEvent(activity, event, JSONObject(payload).toString())
        }

        if (Looper.myLooper() == Looper.getMainLooper()) {
            action()
            return
        }

        Handler(Looper.getMainLooper()).post { action() }
    }

    private fun hasLocationPermission(activity: FragmentActivity): Boolean {
        val fine = ContextCompat.checkSelfPermission(activity, Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED
        val coarse = ContextCompat.checkSelfPermission(activity, Manifest.permission.ACCESS_COARSE_LOCATION) == PackageManager.PERMISSION_GRANTED

        return fine || coarse
    }

    private fun permissionState(activity: FragmentActivity): String {
        return if (hasLocationPermission(activity)) "granted" else "denied"
    }

    private fun isLocationEnabled(activity: FragmentActivity): Boolean {
        val manager = activity.getSystemService(Context.LOCATION_SERVICE) as? LocationManager ?: return false

        return try {
            manager.isProviderEnabled(LocationManager.GPS_PROVIDER) || manager.isProviderEnabled(LocationManager.NETWORK_PROVIDER)
        } catch (_: Exception) {
            false
        }
    }

    private fun profileIntervals(activeProfile: String): Pair<Long, Long> {
        return when (activeProfile) {
            "navigation" -> 1000L to 500L
            "eco" -> 15000L to 5000L
            else -> 5000L to 1500L
        }
    }

    private fun createLocationRequest(activeProfile: String): LocationRequest {
        val (interval, minInterval) = profileIntervals(activeProfile)

        return LocationRequest.Builder(Priority.PRIORITY_HIGH_ACCURACY, interval)
            .setMinUpdateIntervalMillis(minInterval)
            .setMaxUpdateDelayMillis(interval * 2)
            .setWaitForAccurateLocation(activeProfile == "navigation")
            .build()
    }

    private fun emitPosition(activity: FragmentActivity, location: Location) {
        val sessionId = activeSessionId ?: return

        dispatchEvent(activity, EVENT_POSITION, mapOf(
            "id" to sessionId,
            "lat" to location.latitude,
            "lon" to location.longitude,
            "accuracy" to location.accuracy.toDouble(),
            "speed" to if (location.hasSpeed()) location.speed.toDouble() else 0.0,
            "heading" to if (location.hasBearing()) location.bearing.toDouble() else 0.0,
            "timestamp" to location.time,
            "profile" to profile,
        ))

        evaluateGeofences(activity, location.latitude, location.longitude, emitInsideHeartbeat)
    }

    private fun stopNativeLocationUpdates() {
        val callback = locationCallback
        val client = fusedLocationClient

        if (callback != null && client != null) {
            client.removeLocationUpdates(callback)
        }

        locationCallback = null
    }

    private fun startNativeLocationUpdates(activity: FragmentActivity): Boolean {
        return try {
            val client = LocationServices.getFusedLocationProviderClient(activity)
            val callback = object : LocationCallback() {
                override fun onLocationResult(result: LocationResult) {
                    val latest = result.lastLocation ?: return

                    lastKnownLocation = latest
                    emitPosition(activity, latest)
                }
            }

            client.requestLocationUpdates(createLocationRequest(profile), callback, Looper.getMainLooper())

            client.lastLocation
                .addOnSuccessListener { location ->
                    if (location != null && activeSessionId != null) {
                        lastKnownLocation = location
                        emitPosition(activity, location)
                    }
                }

            fusedLocationClient = client
            locationCallback = callback

            true
        } catch (_: SecurityException) {
            false
        } catch (_: Exception) {
            false
        }
    }

    private inline fun guardedExecute(block: () -> Map<String, Any>): Map<String, Any> {
        return try {
            block()
        } catch (throwable: Throwable) {
            val message = throwable.message?.trim().takeUnless { it.isNullOrEmpty() }
                ?: throwable::class.java.name

            BridgeResponse.error("EXECUTION_FAILED", "Unexpected error: $message")
        }
    }

    private fun normalizeProfile(raw: String): String {
        val normalized = raw.lowercase()

        return if (normalized in listOf("eco", "balanced", "navigation")) normalized else "balanced"
    }

    private fun haversineMeters(lat1: Double, lon1: Double, lat2: Double, lon2: Double): Double {
        val earthRadius = 6371000.0
        val dLat = Math.toRadians(lat2 - lat1)
        val dLon = Math.toRadians(lon2 - lon1)

        val a = sin(dLat / 2).pow(2.0) +
            cos(Math.toRadians(lat1)) * cos(Math.toRadians(lat2)) * sin(dLon / 2).pow(2.0)
        val c = 2 * asin(sqrt(a))

        return earthRadius * c
    }

    private fun evaluateGeofences(activity: FragmentActivity, lat: Double, lon: Double, emitInsideHeartbeat: Boolean) {
        val sessionId = activeSessionId ?: return

        for (entry in geofences.values) {
            val distance = haversineMeters(lat, lon, entry.lat, entry.lon)
            val isInside = distance <= entry.radius
            val wasInside = insideState[entry.id] ?: false

            val basePayload = mapOf(
                "id" to sessionId,
                "geofenceId" to entry.id,
                "name" to entry.name,
                "lat" to entry.lat,
                "lon" to entry.lon,
                "radius" to entry.radius,
                "distanceMeters" to distance,
                "isInside" to isInside,
                "wasInside" to wasInside,
                "group" to (entry.group ?: ""),
                "timestamp" to System.currentTimeMillis(),
            )

            if (!wasInside && isInside) {
                dispatchEvent(activity, EVENT_ENTER, basePayload)
            }

            if (wasInside && !isInside) {
                dispatchEvent(activity, EVENT_EXIT, basePayload)
            }

            if (wasInside && isInside && emitInsideHeartbeat) {
                dispatchEvent(activity, EVENT_INSIDE, basePayload)
            }

            insideState[entry.id] = isInside
        }
    }

    class StartSession(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            return guardedExecute {
                if (activeSessionId != null) {
                    return@guardedExecute BridgeResponse.error("ALREADY_ACTIVE", "A navigation session is already active")
                }

                if (!hasLocationPermission(activity)) {
                    activity.runOnUiThread {
                        ActivityCompat.requestPermissions(
                            activity,
                            arrayOf(
                                Manifest.permission.ACCESS_FINE_LOCATION,
                                Manifest.permission.ACCESS_COARSE_LOCATION,
                            ),
                            LOCATION_PERMISSION_REQUEST_CODE,
                        )
                    }

                    dispatchEvent(activity, EVENT_PROVIDER, mapOf(
                        "provider" to "gps",
                        "status" to "authorization_pending",
                        "locationEnabled" to isLocationEnabled(activity),
                    ))

                    return@guardedExecute BridgeResponse.error("AUTHORIZATION_PENDING", "Location authorization request is pending")
                }

                if (!isLocationEnabled(activity)) {
                    dispatchEvent(activity, EVENT_PROVIDER, mapOf(
                        "provider" to "gps",
                        "status" to "provider_disabled",
                        "locationEnabled" to false,
                    ))

                    return@guardedExecute BridgeResponse.error("LOCATION_DISABLED", "Location services are disabled")
                }

                activeSessionId = asString(parameters["id"], java.util.UUID.randomUUID().toString())
                profile = normalizeProfile(asString(parameters["profile"], "balanced"))
                datasetVersion = asString(parameters["datasetVersion"], "v1")
                emitInsideHeartbeat = asBoolean(parameters["emit_inside_heartbeat"], false)

                val lat = asDouble(parameters["lat"])
                val lon = asDouble(parameters["lon"])
                val speed = asDouble(parameters["speed"])
                val heading = asDouble(parameters["heading"])
                val started = startNativeLocationUpdates(activity)

                if (!started) {
                    val failedId = activeSessionId
                    activeSessionId = null

                    return@guardedExecute BridgeResponse.error("LOCATION_START_FAILED", "Failed to start native location updates", mapOf(
                        "id" to (failedId ?: ""),
                    ))
                }

                dispatchEvent(activity, EVENT_PROVIDER, mapOf(
                    "provider" to "gps",
                    "status" to "active",
                    "locationEnabled" to isLocationEnabled(activity),
                ))

                if (lat != null && lon != null) {
                    dispatchEvent(activity, EVENT_POSITION, mapOf(
                        "id" to activeSessionId.orEmpty(),
                        "lat" to lat,
                        "lon" to lon,
                        "accuracy" to (asDouble(parameters["accuracy"], 15.0) ?: 15.0),
                        "speed" to (speed ?: 0.0),
                        "heading" to (heading ?: 0.0),
                        "timestamp" to System.currentTimeMillis(),
                        "profile" to profile,
                    ))

                    evaluateGeofences(activity, lat, lon, emitInsideHeartbeat)
                }

                BridgeResponse.success(mapOf(
                    "status" to "active",
                    "id" to activeSessionId.orEmpty(),
                    "profile" to profile,
                    "datasetVersion" to datasetVersion,
                    "geofenceCount" to geofences.size,
                ))
            }
        }
    }

    class StopSession(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            return guardedExecute {
                val id = activeSessionId ?: return@guardedExecute BridgeResponse.error("NO_ACTIVE_SESSION", "No active navigation session")

                stopNativeLocationUpdates()
                activeSessionId = null
                emitInsideHeartbeat = false
                lastKnownLocation = null
                insideState.clear()

                dispatchEvent(activity, EVENT_PROVIDER, mapOf(
                    "provider" to "gps",
                    "status" to "idle",
                    "locationEnabled" to isLocationEnabled(activity),
                ))

                BridgeResponse.success(mapOf(
                    "status" to "stopped",
                    "id" to id,
                ))
            }
        }
    }

    class GetStatus(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            return guardedExecute {
                val latest = lastKnownLocation

                BridgeResponse.success(mapOf(
                    "active" to (activeSessionId != null),
                    "id" to (activeSessionId ?: ""),
                    "profile" to profile,
                    "datasetVersion" to datasetVersion,
                    "geofenceCount" to geofences.size,
                    "provider" to "gps",
                    "permission" to permissionState(activity),
                    "locationEnabled" to isLocationEnabled(activity),
                    "lastLat" to (latest?.latitude ?: 0.0),
                    "lastLon" to (latest?.longitude ?: 0.0),
                    "lastTimestamp" to (latest?.time ?: 0L),
                    "background_workers_enabled" to asBoolean(parameters["background_workers_enabled"], false),
                    "scheduled_tasks_enabled" to asBoolean(parameters["scheduled_tasks_enabled"], false),
                    "refresh_interval_minutes" to maxOf(15, (parameters["refresh_interval_minutes"] as? Number)?.toInt() ?: 30),
                ))
            }
        }
    }

    class UpsertGeofences(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            return guardedExecute {
                @Suppress("UNCHECKED_CAST")
                val incoming = parameters["geofences"] as? List<Map<String, Any>> ?: emptyList()

                val replace = asBoolean(parameters["replace"], false)

                if (replace) {
                    geofences.clear()
                    insideState.clear()
                }

                for (entry in incoming) {
                    val id = asString(entry["id"])
                    val name = asString(entry["name"], id)
                    val lat = asDouble(entry["lat"]) ?: continue
                    val lon = asDouble(entry["lon"]) ?: continue
                    val radius = asDouble(entry["radius"], 804.67) ?: 804.67
                    val group = asString(entry["group"], "").ifBlank { null }

                    if (id.isBlank()) {
                        continue
                    }

                    geofences[id] = Geofence(
                        id = id,
                        name = if (name.isBlank()) id else name,
                        lat = lat,
                        lon = lon,
                        radius = if (radius <= 0.0) 1.0 else radius,
                        group = group,
                    )
                }

                datasetVersion = asString(parameters["datasetVersion"], datasetVersion)
                val revision = (parameters["revision"] as? Number)?.toInt()
                val activeWindow = minOf(20, maxOf(1, (parameters["active_os_geofence_window_size"] as? Number)?.toInt() ?: 20))

                dispatchEvent(activity, EVENT_DATASET, mapOf(
                    "datasetVersion" to datasetVersion,
                    "totalGeofences" to geofences.size,
                    "activeOsWindowSize" to activeWindow,
                    "revision" to (revision ?: 0),
                ))

                BridgeResponse.success(mapOf(
                    "datasetVersion" to datasetVersion,
                    "totalGeofences" to geofences.size,
                    "revision" to (revision ?: 0),
                    "activeOsWindowSize" to activeWindow,
                ))
            }
        }
    }

    class ClearGeofences(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            return guardedExecute {
                @Suppress("UNCHECKED_CAST")
                val ids = (parameters["ids"] as? List<Any>)?.mapNotNull { (it as? String)?.trim() } ?: emptyList()
                val group = asString(parameters["group"], "").ifBlank { null }

                if (ids.isEmpty() && group == null) {
                    geofences.clear()
                    insideState.clear()
                } else {
                    if (ids.isNotEmpty()) {
                        ids.forEach {
                            geofences.remove(it)
                            insideState.remove(it)
                        }
                    }

                    if (group != null) {
                        val toRemove = geofences.values.filter { it.group == group }.map { it.id }
                        toRemove.forEach {
                            geofences.remove(it)
                            insideState.remove(it)
                        }
                    }
                }

                BridgeResponse.success(mapOf(
                    "totalGeofences" to geofences.size,
                ))
            }
        }
    }

    class SetTrackingProfile(private val activity: FragmentActivity) : BridgeFunction {
        override fun execute(parameters: Map<String, Any>): Map<String, Any> {
            return guardedExecute {
                profile = normalizeProfile(asString(parameters["profile"], profile))

                if (activeSessionId != null && hasLocationPermission(activity)) {
                    stopNativeLocationUpdates()
                    startNativeLocationUpdates(activity)
                }

                BridgeResponse.success(mapOf(
                    "profile" to profile,
                ))
            }
        }
    }
}
