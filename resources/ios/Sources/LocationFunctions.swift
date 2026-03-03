import Foundation
import CoreLocation

enum LocationFunctions {

    private static let defaultsKey = "nativephp_mobile_location"
    private static let eventPosition = "Native\\Mobile\\Events\\Location\\PositionUpdated"
    private static let eventEnter = "Native\\Mobile\\Events\\Location\\GeofenceEntered"
    private static let eventExit = "Native\\Mobile\\Events\\Location\\GeofenceExited"
    private static let eventInside = "Native\\Mobile\\Events\\Location\\GeofenceInside"
    private static let eventProvider = "Native\\Mobile\\Events\\Location\\ProviderStatusChanged"
    private static let eventDataset = "Native\\Mobile\\Events\\Location\\GeofenceDatasetUpdated"

    private struct Geofence {
        let id: String
        let name: String
        let lat: Double
        let lon: Double
        let radius: Double
        let group: String?
    }

    private static var geofences: [String: Geofence] = [:]
    private static var insideState: [String: Bool] = [:]
    private static var manager: CLLocationManager?
    private static var managerDelegate: DelegateProxy?
    private static var activeSessionId: String?
    private static var profile: String = "balanced"
    private static var datasetVersion: String = "v1"
    private static var emitInsideHeartbeat: Bool = false
    private static var lastLocation: CLLocation?

    private final class DelegateProxy: NSObject, CLLocationManagerDelegate {
        func locationManager(_ manager: CLLocationManager, didUpdateLocations locations: [CLLocation]) {
            guard let latest = locations.last else {
                return
            }

            LocationFunctions.handleLocationUpdate(latest)
        }

        func locationManager(_ manager: CLLocationManager, didChangeAuthorization status: CLAuthorizationStatus) {
            let active = LocationFunctions.activeSessionId != nil
            let enabled = CLLocationManager.locationServicesEnabled()

            if active && LocationFunctions.hasPermission(status) {
                manager.startUpdatingLocation()
            }

            LocationFunctions.dispatchEvent(LocationFunctions.eventProvider, [
                "provider": "gps",
                "status": LocationFunctions.authorizationStatusString(status),
                "locationEnabled": enabled,
            ])
        }

        func locationManager(_ manager: CLLocationManager, didFailWithError error: Error) {
            LocationFunctions.dispatchEvent(LocationFunctions.eventProvider, [
                "provider": "gps",
                "status": "error",
                "locationEnabled": CLLocationManager.locationServicesEnabled(),
                "error": error.localizedDescription,
            ])
        }
    }

    private static func asString(_ value: Any?, fallback: String = "") -> String {
        guard let raw = value as? String else {
            return fallback
        }

        let trimmed = raw.trimmingCharacters(in: .whitespacesAndNewlines)
        return trimmed.isEmpty ? fallback : trimmed
    }

    private static func asBool(_ value: Any?, fallback: Bool) -> Bool {
        if let boolValue = value as? Bool {
            return boolValue
        }

        if let intValue = value as? Int {
            return intValue != 0
        }

        if let stringValue = value as? String {
            switch stringValue.trimmingCharacters(in: .whitespacesAndNewlines).lowercased() {
            case "1", "true", "yes", "on":
                return true
            case "0", "false", "no", "off":
                return false
            default:
                return fallback
            }
        }

        return fallback
    }

    private static func asDouble(_ value: Any?, fallback: Double? = nil) -> Double? {
        if let number = value as? NSNumber {
            return number.doubleValue
        }

        if let value = value as? Double {
            return value
        }

        if let value = value as? String, let parsed = Double(value) {
            return parsed
        }

        return fallback
    }

    private static func normalizeProfile(_ profile: String) -> String {
        let normalized = profile.lowercased()
        if ["eco", "balanced", "navigation"].contains(normalized) {
            return normalized
        }

        return "balanced"
    }

    private static func loadState() -> [String: Any] {
        UserDefaults.standard.dictionary(forKey: defaultsKey) ?? [:]
    }

    private static func saveState(_ updater: ([String: Any]) -> [String: Any]) {
        let current = loadState()
        let next = updater(current)
        UserDefaults.standard.set(next, forKey: defaultsKey)
    }

    private static func dispatchEvent(_ event: String, _ payload: [String: Any?]) {
        DispatchQueue.main.async {
            LaravelBridge.shared.send?(event, payload)
        }
    }

    private static func ensureManager() -> CLLocationManager {
        if let existing = manager {
            return existing
        }

        let created = CLLocationManager()
        let delegate = DelegateProxy()

        created.delegate = delegate
        created.pausesLocationUpdatesAutomatically = false
        created.allowsBackgroundLocationUpdates = false

        manager = created
        managerDelegate = delegate

        return created
    }

    private static func hasPermission(_ status: CLAuthorizationStatus) -> Bool {
        switch status {
        case .authorizedAlways, .authorizedWhenInUse:
            return true
        default:
            return false
        }
    }

    private static func authorizationStatusString(_ status: CLAuthorizationStatus) -> String {
        switch status {
        case .authorizedAlways, .authorizedWhenInUse:
            return "granted"
        case .denied:
            return "denied"
        case .restricted:
            return "restricted"
        case .notDetermined:
            return "undetermined"
        @unknown default:
            return "unknown"
        }
    }

    private static func activeAuthorizationStatus(from manager: CLLocationManager) -> CLAuthorizationStatus {
        if #available(iOS 14.0, *) {
            return manager.authorizationStatus
        }

        return CLLocationManager.authorizationStatus()
    }

    private static func applyProfile(_ profile: String, to manager: CLLocationManager) {
        switch profile {
        case "navigation":
            manager.desiredAccuracy = kCLLocationAccuracyBestForNavigation
            manager.distanceFilter = 5
            manager.activityType = .automotiveNavigation
            manager.pausesLocationUpdatesAutomatically = false
        case "eco":
            manager.desiredAccuracy = kCLLocationAccuracyHundredMeters
            manager.distanceFilter = 50
            manager.activityType = .other
            manager.pausesLocationUpdatesAutomatically = true
        default:
            manager.desiredAccuracy = kCLLocationAccuracyNearestTenMeters
            manager.distanceFilter = 15
            manager.activityType = .otherNavigation
            manager.pausesLocationUpdatesAutomatically = true
        }
    }

    private static func handleLocationUpdate(_ location: CLLocation) {
        lastLocation = location

        guard let id = activeSessionId else {
            return
        }

        let heading = location.course >= 0 ? location.course : 0
        let speed = location.speed >= 0 ? location.speed : 0

        dispatchEvent(eventPosition, [
            "id": id,
            "lat": location.coordinate.latitude,
            "lon": location.coordinate.longitude,
            "accuracy": location.horizontalAccuracy,
            "speed": speed,
            "heading": heading,
            "timestamp": Int(location.timestamp.timeIntervalSince1970 * 1000),
            "profile": profile,
        ])

        evaluateGeofences(
            sessionId: id,
            lat: location.coordinate.latitude,
            lon: location.coordinate.longitude,
            emitInsideHeartbeat: emitInsideHeartbeat
        )
    }

    private static func haversineMeters(lat1: Double, lon1: Double, lat2: Double, lon2: Double) -> Double {
        let earthRadius = 6371000.0
        let dLat = (lat2 - lat1) * .pi / 180.0
        let dLon = (lon2 - lon1) * .pi / 180.0

        let a = sin(dLat / 2) * sin(dLat / 2)
            + cos(lat1 * .pi / 180.0) * cos(lat2 * .pi / 180.0)
            * sin(dLon / 2) * sin(dLon / 2)
        let c = 2 * atan2(sqrt(a), sqrt(1 - a))

        return earthRadius * c
    }

    private static func evaluateGeofences(sessionId: String, lat: Double, lon: Double, emitInsideHeartbeat: Bool) {
        for geofence in geofences.values {
            let distance = haversineMeters(lat1: lat, lon1: lon, lat2: geofence.lat, lon2: geofence.lon)
            let isInside = distance <= geofence.radius
            let wasInside = insideState[geofence.id] ?? false

            let basePayload: [String: Any?] = [
                "id": sessionId,
                "geofenceId": geofence.id,
                "name": geofence.name,
                "lat": geofence.lat,
                "lon": geofence.lon,
                "radius": geofence.radius,
                "distanceMeters": distance,
                "isInside": isInside,
                "wasInside": wasInside,
                "group": geofence.group ?? "",
                "timestamp": Int(Date().timeIntervalSince1970 * 1000),
            ]

            if !wasInside && isInside {
                dispatchEvent(eventEnter, basePayload)
            }

            if wasInside && !isInside {
                dispatchEvent(eventExit, basePayload)
            }

            if wasInside && isInside && emitInsideHeartbeat {
                dispatchEvent(eventInside, basePayload)
            }

            insideState[geofence.id] = isInside
        }
    }

    class StartSession: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            let manager = LocationFunctions.ensureManager()
            let authStatus = LocationFunctions.activeAuthorizationStatus(from: manager)

            if LocationFunctions.activeSessionId != nil {
                return BridgeResponse.error(code: "ALREADY_ACTIVE", message: "A navigation session is already active")
            }

            if !CLLocationManager.locationServicesEnabled() {
                LocationFunctions.dispatchEvent(LocationFunctions.eventProvider, [
                    "provider": "gps",
                    "status": "provider_disabled",
                    "locationEnabled": false,
                ])

                return BridgeResponse.error(code: "LOCATION_DISABLED", message: "Location services are disabled")
            }

            if authStatus == .notDetermined {
                manager.requestWhenInUseAuthorization()

                LocationFunctions.dispatchEvent(LocationFunctions.eventProvider, [
                    "provider": "gps",
                    "status": "authorization_pending",
                    "locationEnabled": CLLocationManager.locationServicesEnabled(),
                ])

                return BridgeResponse.error(code: "AUTHORIZATION_PENDING", message: "Location authorization request is pending")
            }

            if !LocationFunctions.hasPermission(authStatus) {
                LocationFunctions.dispatchEvent(LocationFunctions.eventProvider, [
                    "provider": "gps",
                    "status": "permission_denied",
                    "locationEnabled": CLLocationManager.locationServicesEnabled(),
                ])

                return BridgeResponse.error(code: "PERMISSION_DENIED", message: "Location permission not granted")
            }

            let id = LocationFunctions.asString(parameters["id"], fallback: UUID().uuidString)
            let profile = LocationFunctions.normalizeProfile(LocationFunctions.asString(parameters["profile"], fallback: "balanced"))
            let datasetVersion = LocationFunctions.asString(parameters["datasetVersion"], fallback: "v1")
            let emitInsideHeartbeat = LocationFunctions.asBool(parameters["emit_inside_heartbeat"], fallback: false)

            LocationFunctions.activeSessionId = id
            LocationFunctions.profile = profile
            LocationFunctions.datasetVersion = datasetVersion
            LocationFunctions.emitInsideHeartbeat = emitInsideHeartbeat

            LocationFunctions.applyProfile(profile, to: manager)
            manager.startUpdatingLocation()

            LocationFunctions.saveState { current in
                var next = current
                next["active"] = true
                next["id"] = id
                next["profile"] = profile
                next["datasetVersion"] = datasetVersion
                return next
            }

            LocationFunctions.dispatchEvent(LocationFunctions.eventProvider, [
                "provider": "gps",
                "status": "active",
                "locationEnabled": CLLocationManager.locationServicesEnabled(),
            ])

            if let lat = LocationFunctions.asDouble(parameters["lat"]), let lon = LocationFunctions.asDouble(parameters["lon"]) {
                LocationFunctions.dispatchEvent(LocationFunctions.eventPosition, [
                    "id": id,
                    "lat": lat,
                    "lon": lon,
                    "accuracy": LocationFunctions.asDouble(parameters["accuracy"], fallback: 15.0) ?? 15.0,
                    "speed": LocationFunctions.asDouble(parameters["speed"], fallback: 0.0) ?? 0.0,
                    "heading": LocationFunctions.asDouble(parameters["heading"], fallback: 0.0) ?? 0.0,
                    "timestamp": Int(Date().timeIntervalSince1970 * 1000),
                    "profile": profile,
                ])

                LocationFunctions.evaluateGeofences(sessionId: id, lat: lat, lon: lon, emitInsideHeartbeat: emitInsideHeartbeat)
            }

            return BridgeResponse.success(data: [
                "status": "active",
                "id": id,
                "profile": profile,
                "datasetVersion": datasetVersion,
                "geofenceCount": LocationFunctions.geofences.count,
            ])
        }
    }

    class StopSession: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            let manager = LocationFunctions.ensureManager()
            let active = LocationFunctions.activeSessionId != nil

            if !active {
                return BridgeResponse.error(code: "NO_ACTIVE_SESSION", message: "No active navigation session")
            }

            let id = LocationFunctions.activeSessionId ?? ""

            manager.stopUpdatingLocation()

            LocationFunctions.activeSessionId = nil
            LocationFunctions.emitInsideHeartbeat = false
            LocationFunctions.lastLocation = nil

            LocationFunctions.saveState { current in
                var next = current
                next["active"] = false
                return next
            }

            LocationFunctions.insideState.removeAll()

            LocationFunctions.dispatchEvent(LocationFunctions.eventProvider, [
                "provider": "gps",
                "status": "idle",
                "locationEnabled": CLLocationManager.locationServicesEnabled(),
            ])

            return BridgeResponse.success(data: [
                "status": "stopped",
                "id": id,
            ])
        }
    }

    class GetStatus: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            let state = LocationFunctions.loadState()
            let manager = LocationFunctions.ensureManager()
            let authStatus = LocationFunctions.activeAuthorizationStatus(from: manager)
            let latest = LocationFunctions.lastLocation

            return BridgeResponse.success(data: [
                "active": LocationFunctions.activeSessionId != nil,
                "id": LocationFunctions.activeSessionId ?? LocationFunctions.asString(state["id"], fallback: ""),
                "profile": LocationFunctions.profile,
                "datasetVersion": LocationFunctions.datasetVersion,
                "geofenceCount": LocationFunctions.geofences.count,
                "provider": "gps",
                "permission": LocationFunctions.authorizationStatusString(authStatus),
                "locationEnabled": CLLocationManager.locationServicesEnabled(),
                "lastLat": latest?.coordinate.latitude ?? 0,
                "lastLon": latest?.coordinate.longitude ?? 0,
                "lastTimestamp": latest != nil ? Int((latest?.timestamp.timeIntervalSince1970 ?? 0) * 1000) : 0,
                "background_workers_enabled": LocationFunctions.asBool(parameters["background_workers_enabled"], fallback: false),
                "scheduled_tasks_enabled": LocationFunctions.asBool(parameters["scheduled_tasks_enabled"], fallback: false),
                "refresh_interval_minutes": max(15, Int((parameters["refresh_interval_minutes"] as? NSNumber)?.intValue ?? 30)),
            ])
        }
    }

    class UpsertGeofences: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            let replace = LocationFunctions.asBool(parameters["replace"], fallback: false)

            if replace {
                LocationFunctions.geofences.removeAll()
                LocationFunctions.insideState.removeAll()
            }

            let entries = parameters["geofences"] as? [[String: Any]] ?? []

            for entry in entries {
                let id = LocationFunctions.asString(entry["id"])

                guard !id.isEmpty,
                      let lat = LocationFunctions.asDouble(entry["lat"]),
                      let lon = LocationFunctions.asDouble(entry["lon"])
                else {
                    continue
                }

                let name = LocationFunctions.asString(entry["name"], fallback: id)
                let radius = max(1.0, LocationFunctions.asDouble(entry["radius"], fallback: 804.67) ?? 804.67)
                let group = LocationFunctions.asString(entry["group"], fallback: "")

                LocationFunctions.geofences[id] = Geofence(
                    id: id,
                    name: name.isEmpty ? id : name,
                    lat: lat,
                    lon: lon,
                    radius: radius,
                    group: group.isEmpty ? nil : group
                )
            }

            let datasetVersion = LocationFunctions.asString(parameters["datasetVersion"], fallback: "v1")
            let revision = (parameters["revision"] as? NSNumber)?.intValue
            let activeWindow = min(20, max(1, (parameters["active_os_geofence_window_size"] as? NSNumber)?.intValue ?? 20))

            LocationFunctions.saveState { current in
                var next = current
                next["datasetVersion"] = datasetVersion
                return next
            }

            LocationFunctions.dispatchEvent(LocationFunctions.eventDataset, [
                "datasetVersion": datasetVersion,
                "totalGeofences": LocationFunctions.geofences.count,
                "activeOsWindowSize": activeWindow,
                "revision": revision,
            ])

            return BridgeResponse.success(data: [
                "datasetVersion": datasetVersion,
                "totalGeofences": LocationFunctions.geofences.count,
                "revision": revision,
                "activeOsWindowSize": activeWindow,
            ])
        }
    }

    class ClearGeofences: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            let ids = (parameters["ids"] as? [Any] ?? []).compactMap { ($0 as? String)?.trimmingCharacters(in: .whitespacesAndNewlines) }
            let group = LocationFunctions.asString(parameters["group"], fallback: "")

            if ids.isEmpty && group.isEmpty {
                LocationFunctions.geofences.removeAll()
                LocationFunctions.insideState.removeAll()
            } else {
                for id in ids {
                    LocationFunctions.geofences.removeValue(forKey: id)
                    LocationFunctions.insideState.removeValue(forKey: id)
                }

                if !group.isEmpty {
                    let toRemove = LocationFunctions.geofences.values.filter { $0.group == group }.map { $0.id }
                    for id in toRemove {
                        LocationFunctions.geofences.removeValue(forKey: id)
                        LocationFunctions.insideState.removeValue(forKey: id)
                    }
                }
            }

            return BridgeResponse.success(data: [
                "totalGeofences": LocationFunctions.geofences.count,
            ])
        }
    }

    class SetTrackingProfile: BridgeFunction {
        func execute(parameters: [String: Any]) throws -> [String: Any] {
            let profile = LocationFunctions.normalizeProfile(LocationFunctions.asString(parameters["profile"], fallback: "balanced"))

            LocationFunctions.profile = profile

            let manager = LocationFunctions.ensureManager()
            LocationFunctions.applyProfile(profile, to: manager)

            if LocationFunctions.activeSessionId != nil {
                manager.stopUpdatingLocation()
                manager.startUpdatingLocation()
            }

            LocationFunctions.saveState { current in
                var next = current
                next["profile"] = profile
                return next
            }

            return BridgeResponse.success(data: [
                "profile": profile,
            ])
        }
    }
}
