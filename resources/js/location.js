const baseUrl = '/_native/api/call';
const providerNames = ['google', 'mapbox', 'here', 'tomtom'];

function normalizeBridgeResult(raw) {
    if (raw === null || typeof raw === 'undefined') {
        return {
            ok: false,
            data: null,
            error: {
                code: 'INVALID_BRIDGE_RESPONSE',
                message: 'Bridge response was empty',
                recoverable: true,
            },
        };
    }

    const isError = raw?.status === 'error' || !!raw?.error;

    if (isError) {
        const code = raw?.code || raw?.error?.code || 'EXECUTION_FAILED';
        const message = raw?.message || raw?.error?.message || 'Bridge call failed';

        return {
            ok: false,
            data: null,
            error: {
                code,
                message,
                recoverable: true,
            },
        };
    }

    return {
        ok: true,
        data: raw?.data ?? raw ?? {},
        error: null,
    };
}

async function resolveNativeBridgeCall() {
    try {
        const nativeModule = await import('@nativephp/native');

        if (typeof nativeModule.bridgeCall === 'function') {
            return nativeModule.bridgeCall;
        }
    } catch (_) {
    }

    return async (method, params = {}) => {
        const response = await fetch(baseUrl, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
            },
            body: JSON.stringify({ method, params }),
        });

        return response.json();
    };
}

async function call(method, params = {}) {
    try {
        const bridgeCall = await resolveNativeBridgeCall();
        const raw = await bridgeCall(method, params);

        return normalizeBridgeResult(raw);
    } catch (error) {
        return {
            ok: false,
            data: null,
            error: {
                code: 'EXECUTION_FAILED',
                message: error instanceof Error ? error.message : 'Bridge call failed',
                recoverable: true,
            },
        };
    }
}

function normalizeProvider(provider) {
    const normalized = String(provider || 'google').trim().toLowerCase();

    return providerNames.includes(normalized) ? normalized : 'google';
}

function requireApiKey(apiKey, provider) {
    if (!apiKey || typeof apiKey !== 'string' || apiKey.trim().length === 0) {
        throw new Error(`Missing API key for provider '${provider}'`);
    }
}

function normalizePoint(point) {
    if (!point || typeof point !== 'object') {
        return null;
    }

    const lat = Number(point.lat);
    const lon = Number(point.lon);

    if (!Number.isFinite(lat) || !Number.isFinite(lon)) {
        return null;
    }

    return { lat, lon };
}

function normalizePoints(points) {
    if (!Array.isArray(points)) {
        return [];
    }

    return points.map(normalizePoint).filter(Boolean);
}

function toFiniteNumberOrNull(value) {
    const numeric = Number(value);

    return Number.isFinite(numeric) ? numeric : null;
}

function toTimestampMs(value) {
    const numeric = Number(value);

    if (!Number.isFinite(numeric)) {
        return Date.now();
    }

    return numeric < 10_000_000_000 ? numeric * 1000 : numeric;
}

function haversineDistanceMeters(a, b) {
    const dLat = ((b.lat - a.lat) * Math.PI) / 180;
    const dLon = ((b.lon - a.lon) * Math.PI) / 180;
    const x =
        Math.sin(dLat / 2) * Math.sin(dLat / 2) +
        Math.cos((a.lat * Math.PI) / 180) * Math.cos((b.lat * Math.PI) / 180) * Math.sin(dLon / 2) * Math.sin(dLon / 2);

    return 6371000 * (2 * Math.atan2(Math.sqrt(x), Math.sqrt(1 - x)));
}

function computeBearingDegrees(a, b) {
    const lat1 = (a.lat * Math.PI) / 180;
    const lat2 = (b.lat * Math.PI) / 180;
    const dLon = ((b.lon - a.lon) * Math.PI) / 180;
    const y = Math.sin(dLon) * Math.cos(lat2);
    const x = Math.cos(lat1) * Math.sin(lat2) - Math.sin(lat1) * Math.cos(lat2) * Math.cos(dLon);
    const bearing = (Math.atan2(y, x) * 180) / Math.PI;

    return (bearing + 360) % 360;
}

function degreesToCardinal(value) {
    const degrees = toFiniteNumberOrNull(value);

    if (degrees === null) {
        return null;
    }

    const normalized = ((degrees % 360) + 360) % 360;
    const directions = ['N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW'];
    const index = Math.round(normalized / 45) % 8;

    return directions[index];
}

function estimateMotion(position, previousPosition = null) {
    const currentPoint = normalizePoint(position);

    if (!currentPoint) {
        return {
            speedKph: 0,
            speedMps: 0,
            directionDegrees: null,
            directionCardinal: null,
            speedSource: 'none',
            directionSource: 'none',
            distanceMeters: 0,
            elapsedSeconds: 0,
        };
    }

    const currentTimestamp = toTimestampMs(position?.timestamp);
    const currentSpeedMps = Math.max(0, Number(position?.speed || 0));
    const hasCurrentSpeed = Number.isFinite(currentSpeedMps) && currentSpeedMps > 0;
    const currentHeading = toFiniteNumberOrNull(position?.heading);

    const previousPoint = normalizePoint(previousPosition);
    const previousTimestamp = toTimestampMs(previousPosition?.timestamp);
    const hasPrevious = !!previousPoint;
    const elapsedSeconds = hasPrevious ? Math.max(0, (currentTimestamp - previousTimestamp) / 1000) : 0;
    const distanceMeters = hasPrevious ? haversineDistanceMeters(previousPoint, currentPoint) : 0;
    const distanceSpeedMps = elapsedSeconds > 0 ? distanceMeters / elapsedSeconds : 0;
    const hasDistanceSpeed = Number.isFinite(distanceSpeedMps) && distanceSpeedMps > 0;

    let speedMps = 0;
    let speedSource = 'fallback';

    if (hasCurrentSpeed && hasDistanceSpeed) {
        speedMps = currentSpeedMps * 0.7 + distanceSpeedMps * 0.3;
        speedSource = 'fused';
    } else if (hasCurrentSpeed) {
        speedMps = currentSpeedMps;
        speedSource = 'phone_velocity';
    } else if (hasDistanceSpeed) {
        speedMps = distanceSpeedMps;
        speedSource = 'distance_time';
    }

    let directionDegrees = currentHeading;
    let directionSource = currentHeading !== null ? 'phone_heading' : 'none';

    if (directionDegrees === null && hasPrevious && distanceMeters >= 2) {
        directionDegrees = computeBearingDegrees(previousPoint, currentPoint);
        directionSource = 'bearing';
    }

    const speedKph = Math.max(0, speedMps) * 3.6;

    return {
        speedKph,
        speedMps,
        directionDegrees,
        directionCardinal: degreesToCardinal(directionDegrees),
        speedSource,
        directionSource,
        distanceMeters,
        elapsedSeconds,
    };
}

function durationSeconds(value) {
    if (typeof value === 'number') {
        return value;
    }

    const raw = String(value || '').trim();

    if (raw.endsWith('s')) {
        return Number(raw.slice(0, -1)) || 0;
    }

    return Number(raw) || 0;
}

function mapboxGeometryToPoints(geometry) {
    const coords = geometry?.coordinates;

    if (!Array.isArray(coords)) {
        return [];
    }

    return coords
        .map((coord) => (Array.isArray(coord) && coord.length >= 2 ? { lat: Number(coord[1]), lon: Number(coord[0]) } : null))
        .filter((coord) => coord && Number.isFinite(coord.lat) && Number.isFinite(coord.lon));
}

function providerError(code, message, provider, raw = null) {
    return {
        ok: false,
        data: {
            provider,
            raw,
        },
        error: {
            code,
            message,
            recoverable: true,
        },
    };
}

export async function calculateRoute(origin, destination, waypoints = [], options = {}) {
    const provider = normalizeProvider(options.provider);
    const mode = String(options.mode || 'online').toLowerCase();

    const start = normalizePoint(origin);
    const end = normalizePoint(destination);

    if (!start || !end) {
        return providerError('INVALID_COORDINATES', 'origin and destination must contain lat/lon', provider);
    }

    if (mode === 'offline') {
        const points = [start, ...normalizePoints(waypoints), end];
        let distanceMeters = 0;

        for (let i = 1; i < points.length; i += 1) {
            const a = points[i - 1];
            const b = points[i];
            const dLat = ((b.lat - a.lat) * Math.PI) / 180;
            const dLon = ((b.lon - a.lon) * Math.PI) / 180;
            const x =
                Math.sin(dLat / 2) * Math.sin(dLat / 2) +
                Math.cos((a.lat * Math.PI) / 180) * Math.cos((b.lat * Math.PI) / 180) * Math.sin(dLon / 2) * Math.sin(dLon / 2);
            distanceMeters += 6371000 * (2 * Math.atan2(Math.sqrt(x), Math.sqrt(1 - x)));
        }

        const assumedSpeedKph = Number(options.assumedSpeedKph || 45);
        const duration = distanceMeters / Math.max(1, (assumedSpeedKph * 1000) / 3600);

        return {
            ok: true,
            data: {
                provider: 'offline',
                mode: 'offline',
                geometry: points,
                distanceMeters,
                durationSeconds: duration,
            },
            error: null,
        };
    }

    const apiKey = String(options.apiKey || '').trim();

    try {
        requireApiKey(apiKey, provider);
    } catch (error) {
        return providerError('PROVIDER_KEY_MISSING', error.message, provider);
    }

    try {
        if (provider === 'google') {
            const response = await fetch('https://routes.googleapis.com/directions/v2:computeRoutes', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Goog-Api-Key': apiKey,
                    'X-Goog-FieldMask': 'routes.distanceMeters,routes.duration,routes.polyline.encodedPolyline',
                },
                body: JSON.stringify({
                    origin: { location: { latLng: { latitude: start.lat, longitude: start.lon } } },
                    destination: { location: { latLng: { latitude: end.lat, longitude: end.lon } } },
                    intermediates: normalizePoints(waypoints).map((point) => ({
                        location: { latLng: { latitude: point.lat, longitude: point.lon } },
                    })),
                    travelMode: String(options.travelMode || 'DRIVE').toUpperCase(),
                    routingPreference: String(options.routingPreference || 'TRAFFIC_AWARE'),
                }),
            });

            const raw = await response.json();

            if (!response.ok || !Array.isArray(raw.routes) || raw.routes.length === 0) {
                return providerError('GOOGLE_ROUTE_FAILED', 'Google route request failed', provider, raw);
            }

            const route = raw.routes[0];

            return {
                ok: true,
                data: {
                    provider,
                    mode: 'online',
                    distanceMeters: Number(route.distanceMeters || 0),
                    durationSeconds: durationSeconds(route.duration),
                    encodedPolyline: route?.polyline?.encodedPolyline || '',
                    raw,
                },
                error: null,
            };
        }

        if (provider === 'mapbox') {
            const points = [start, ...normalizePoints(waypoints), end];
            const profile = String(options.profile || 'mapbox/driving-traffic');
            const coordinates = points.map((point) => `${point.lon},${point.lat}`).join(';');
            const url = new URL(`https://api.mapbox.com/directions/v5/${profile}/${coordinates}`);
            url.searchParams.set('access_token', apiKey);
            url.searchParams.set('geometries', 'geojson');
            url.searchParams.set('overview', 'full');
            url.searchParams.set('annotations', String(options.annotations || 'maxspeed,distance,duration'));

            const response = await fetch(url.toString());
            const raw = await response.json();

            if (!response.ok || !Array.isArray(raw.routes) || raw.routes.length === 0) {
                return providerError('MAPBOX_ROUTE_FAILED', 'Mapbox route request failed', provider, raw);
            }

            const route = raw.routes[0];

            return {
                ok: true,
                data: {
                    provider,
                    mode: 'online',
                    distanceMeters: Number(route.distance || 0),
                    durationSeconds: Number(route.duration || 0),
                    geometry: mapboxGeometryToPoints(route.geometry),
                    raw,
                },
                error: null,
            };
        }

        if (provider === 'here') {
            const url = new URL('https://router.hereapi.com/v8/routes');
            url.searchParams.set('apiKey', apiKey);
            url.searchParams.set('transportMode', String(options.transportMode || 'car'));
            url.searchParams.set('origin', `${start.lat},${start.lon}`);
            url.searchParams.set('destination', `${end.lat},${end.lon}`);
            url.searchParams.set('return', String(options.return || 'polyline,summary,actions,instructions'));
            url.searchParams.set('spans', String(options.spans || 'maxSpeed'));

            normalizePoints(waypoints).forEach((point) => {
                url.searchParams.append('via', `${point.lat},${point.lon}`);
            });

            const response = await fetch(url.toString());
            const raw = await response.json();

            if (!response.ok || !Array.isArray(raw.routes) || raw.routes.length === 0) {
                return providerError('HERE_ROUTE_FAILED', 'HERE route request failed', provider, raw);
            }

            const sections = raw.routes[0].sections || [];
            const distanceMeters = sections.reduce((carry, section) => carry + Number(section?.summary?.length || 0), 0);
            const duration = sections.reduce((carry, section) => carry + Number(section?.summary?.duration || 0), 0);

            return {
                ok: true,
                data: {
                    provider,
                    mode: 'online',
                    distanceMeters,
                    durationSeconds: duration,
                    raw,
                },
                error: null,
            };
        }

        if (provider === 'tomtom') {
            const points = [start, ...normalizePoints(waypoints), end];
            const sequence = points.map((point) => `${point.lat},${point.lon}`).join(':');
            const url = new URL(`https://api.tomtom.com/routing/1/calculateRoute/${sequence}/json`);
            url.searchParams.set('key', apiKey);
            url.searchParams.set('traffic', String(options.traffic ?? true));
            url.searchParams.set('travelMode', String(options.travelMode || 'car'));
            url.searchParams.set('routeRepresentation', 'polyline');

            const response = await fetch(url.toString());
            const raw = await response.json();

            if (!response.ok || !Array.isArray(raw.routes) || raw.routes.length === 0) {
                return providerError('TOMTOM_ROUTE_FAILED', 'TomTom route request failed', provider, raw);
            }

            const route = raw.routes[0] || {};
            const geometry = [];
            (route.legs || []).forEach((leg) => {
                (leg.points || []).forEach((point) => {
                    if (Number.isFinite(Number(point.latitude)) && Number.isFinite(Number(point.longitude))) {
                        geometry.push({ lat: Number(point.latitude), lon: Number(point.longitude) });
                    }
                });
            });

            return {
                ok: true,
                data: {
                    provider,
                    mode: 'online',
                    distanceMeters: Number(route?.summary?.lengthInMeters || 0),
                    durationSeconds: Number(route?.summary?.travelTimeInSeconds || 0),
                    geometry,
                    raw,
                },
                error: null,
            };
        }

        return providerError('UNSUPPORTED_PROVIDER', 'Unsupported provider', provider);
    } catch (error) {
        return providerError('EXECUTION_FAILED', error instanceof Error ? error.message : 'Route call failed', provider);
    }
}

export async function snapToRoad(points, options = {}) {
    const provider = normalizeProvider(options.provider);
    const mode = String(options.mode || 'online').toLowerCase();
    const normalized = normalizePoints(points);

    if (normalized.length < 2) {
        return providerError('INVALID_POINTS', 'snapToRoad requires at least 2 points', provider);
    }

    if (mode === 'offline') {
        return {
            ok: true,
            data: {
                provider: 'offline',
                mode: 'offline',
                snappedPoints: normalized,
                geometry: normalized,
            },
            error: null,
        };
    }

    const apiKey = String(options.apiKey || '').trim();

    try {
        requireApiKey(apiKey, provider);
    } catch (error) {
        return providerError('PROVIDER_KEY_MISSING', error.message, provider);
    }

    try {
        if (provider === 'google') {
            const url = new URL('https://roads.googleapis.com/v1/snapToRoads');
            url.searchParams.set('path', normalized.map((point) => `${point.lat},${point.lon}`).join('|'));
            url.searchParams.set('interpolate', String(options.interpolate ?? true));
            url.searchParams.set('key', apiKey);

            const response = await fetch(url.toString());
            const raw = await response.json();

            if (!response.ok) {
                return providerError('GOOGLE_SNAP_FAILED', 'Google snap request failed', provider, raw);
            }

            const snappedPoints = (raw.snappedPoints || [])
                .map((point) => {
                    const lat = Number(point?.location?.latitude);
                    const lon = Number(point?.location?.longitude);
                    return Number.isFinite(lat) && Number.isFinite(lon) ? { lat, lon, placeId: point.placeId || '' } : null;
                })
                .filter(Boolean);

            return {
                ok: true,
                data: { provider, mode: 'online', snappedPoints, geometry: snappedPoints, raw },
                error: null,
            };
        }

        if (provider === 'mapbox') {
            const profile = String(options.profile || 'mapbox/driving');
            const coordinates = normalized.map((point) => `${point.lon},${point.lat}`).join(';');
            const url = new URL(`https://api.mapbox.com/matching/v5/${profile}/${coordinates}.json`);
            url.searchParams.set('access_token', apiKey);
            url.searchParams.set('geometries', 'geojson');
            url.searchParams.set('overview', 'full');
            url.searchParams.set('annotations', String(options.annotations || 'maxspeed'));

            const response = await fetch(url.toString());
            const raw = await response.json();

            if (!response.ok) {
                return providerError('MAPBOX_SNAP_FAILED', 'Mapbox snap request failed', provider, raw);
            }

            const snappedPoints = (raw.tracepoints || [])
                .map((point) => (Array.isArray(point?.location) ? { lat: Number(point.location[1]), lon: Number(point.location[0]) } : null))
                .filter((point) => point && Number.isFinite(point.lat) && Number.isFinite(point.lon));

            return {
                ok: true,
                data: {
                    provider,
                    mode: 'online',
                    snappedPoints,
                    geometry: mapboxGeometryToPoints(raw?.matchings?.[0]?.geometry),
                    raw,
                },
                error: null,
            };
        }

        if (provider === 'here') {
            return calculateRoute(normalized[0], normalized[normalized.length - 1], normalized.slice(1, -1), {
                ...options,
                provider: 'here',
            });
        }

        if (provider === 'tomtom') {
            const url = new URL('https://api.tomtom.com/snapToRoads/1');
            url.searchParams.set('key', apiKey);
            url.searchParams.set('points', normalized.map((point) => `${point.lon},${point.lat}`).join(';'));
            url.searchParams.set(
                'fields',
                '{projectedPoints{type,geometry{type,coordinates},properties{routeIndex,snapResult}},route{type,geometry{type,coordinates},properties{id,speedLimits{value,unit,type}}}}'
            );
            url.searchParams.set('vehicleType', String(options.vehicleType || 'PassengerCar'));
            url.searchParams.set('measurementSystem', String(options.measurementSystem || 'auto'));

            const response = await fetch(url.toString());
            const raw = await response.json();

            if (!response.ok) {
                return providerError('TOMTOM_SNAP_FAILED', 'TomTom snap request failed', provider, raw);
            }

            const snappedPoints = (raw.projectedPoints || [])
                .map((point) => {
                    const c = point?.geometry?.coordinates;
                    return Array.isArray(c) && c.length >= 2 ? { lat: Number(c[1]), lon: Number(c[0]) } : null;
                })
                .filter((point) => point && Number.isFinite(point.lat) && Number.isFinite(point.lon));

            const geometry = [];
            (raw.route || []).forEach((entry) => {
                (entry?.geometry?.coordinates || []).forEach((coord) => {
                    if (Array.isArray(coord) && coord.length >= 2) {
                        geometry.push({ lat: Number(coord[1]), lon: Number(coord[0]) });
                    }
                });
            });

            return {
                ok: true,
                data: { provider, mode: 'online', snappedPoints, geometry, raw },
                error: null,
            };
        }

        return providerError('UNSUPPORTED_PROVIDER', 'Unsupported provider', provider);
    } catch (error) {
        return providerError('EXECUTION_FAILED', error instanceof Error ? error.message : 'Snap call failed', provider);
    }
}

export async function getSpeedLimit(points, options = {}) {
    const provider = normalizeProvider(options.provider);
    const mode = String(options.mode || 'online').toLowerCase();
    const normalized = normalizePoints(points);

    if (normalized.length < 1) {
        return providerError('INVALID_POINTS', 'getSpeedLimit requires at least one point', provider);
    }

    if (mode === 'offline') {
        return {
            ok: true,
            data: {
                provider: 'offline',
                speedLimit: Number.isFinite(Number(options.fallbackSpeedLimit)) ? Number(options.fallbackSpeedLimit) : null,
                unit: String(options.unit || 'KPH').toUpperCase(),
                source: 'offline-fallback',
            },
            error: null,
        };
    }

    const apiKey = String(options.apiKey || '').trim();

    try {
        requireApiKey(apiKey, provider);
    } catch (error) {
        return providerError('PROVIDER_KEY_MISSING', error.message, provider);
    }

    if (provider === 'google') {
        const url = new URL('https://roads.googleapis.com/v1/speedLimits');
        url.searchParams.set('path', normalized.slice(0, 100).map((point) => `${point.lat},${point.lon}`).join('|'));
        url.searchParams.set('units', String(options.unit || 'KPH').toUpperCase());
        url.searchParams.set('key', apiKey);

        const response = await fetch(url.toString());
        const raw = await response.json();

        if (!response.ok) {
            return providerError('GOOGLE_SPEED_LIMIT_FAILED', 'Google speed limit request failed', provider, raw);
        }

        const first = raw?.speedLimits?.[0] || null;

        return {
            ok: true,
            data: {
                provider,
                speedLimit: first ? Number(first.speedLimit) : null,
                unit: first?.units || 'KPH',
                source: 'roads.speedLimits',
                raw,
            },
            error: null,
        };
    }

    const snapped = await snapToRoad(normalized.length >= 2 ? normalized : [normalized[0], normalized[0]], {
        ...options,
        provider,
        apiKey,
    });

    if (!snapped.ok) {
        return snapped;
    }

    if (provider === 'mapbox') {
        const raw = snapped.data.raw || {};
        const maxspeed = raw?.tracepoints?.[0]?.maxspeed || raw?.matchings?.[0]?.legs?.[0]?.annotation?.maxspeed?.[0] || null;

        return {
            ok: true,
            data: {
                provider,
                speedLimit: maxspeed?.speed ? Number(maxspeed.speed) : null,
                unit: maxspeed?.unit || 'km/h',
                source: 'mapbox.maxspeed',
                raw,
            },
            error: null,
        };
    }

    if (provider === 'here') {
        const raw = snapped.data.raw || {};
        let speedLimit = null;

        const sections = raw?.routes?.[0]?.sections || [];
        for (const section of sections) {
            const spans = section?.spans || [];
            for (const span of spans) {
                if (typeof span?.maxSpeed !== 'undefined') {
                    speedLimit = Number(span.maxSpeed);
                    break;
                }
            }
            if (speedLimit !== null) {
                break;
            }
        }

        return {
            ok: true,
            data: {
                provider,
                speedLimit,
                unit: 'km/h',
                source: 'here.spans.maxSpeed',
                raw,
            },
            error: null,
        };
    }

    if (provider === 'tomtom') {
        const raw = snapped.data.raw || {};
        let entry = null;

        for (const routeEntry of raw.route || []) {
            const speedLimits = routeEntry?.properties?.speedLimits;
            if (speedLimits && typeof speedLimits.value !== 'undefined') {
                entry = speedLimits;
                break;
            }
        }

        return {
            ok: true,
            data: {
                provider,
                speedLimit: entry ? Number(entry.value) : null,
                unit: entry?.unit || 'kmph',
                source: 'tomtom.snapToRoads.speedLimits',
                raw,
            },
            error: null,
        };
    }

    return providerError('UNSUPPORTED_PROVIDER', 'Unsupported provider', provider);
}

export async function processPosition(position, options = {}) {
    const sample = normalizePoint(position);
    if (!sample) {
        return providerError('INVALID_POSITION', 'position must contain lat/lon', normalizeProvider(options.provider));
    }

    const motion = estimateMotion(position, options.previousPosition || null);
    const thresholdKph = Math.max(0, Number(options.overspeedThresholdKph || 0));
    const limitResult = await getSpeedLimit([{ lat: sample.lat, lon: sample.lon }], options);

    const speedLimit = limitResult.ok ? Number(limitResult.data.speedLimit) : Number(options.fallbackSpeedLimit || 0);
    const hasLimit = Number.isFinite(speedLimit) && speedLimit > 0;
    const overLimit = hasLimit ? motion.speedKph > speedLimit + thresholdKph : false;

    return {
        ok: true,
        data: {
            lat: sample.lat,
            lon: sample.lon,
            heading: motion.directionDegrees,
            direction: motion.directionCardinal,
            directionDegrees: motion.directionDegrees,
            directionSource: motion.directionSource,
            speedMps: motion.speedMps,
            speedKph: motion.speedKph,
            speedSource: motion.speedSource,
            distanceMeters: motion.distanceMeters,
            elapsedSeconds: motion.elapsedSeconds,
            speedLimit: hasLimit ? speedLimit : null,
            unit: limitResult.ok ? limitResult.data.unit : String(options.unit || 'KPH'),
            provider: limitResult.ok ? limitResult.data.provider : normalizeProvider(options.provider),
            mode: String(options.mode || 'online').toLowerCase(),
            overLimit,
            timestamp: toTimestampMs(position?.timestamp),
        },
        error: null,
    };
}

export function createMapConfig(options = {}) {
    const provider = normalizeProvider(options.provider);
    const center = normalizePoint(options.center || { lat: 0, lon: 0 }) || { lat: 0, lon: 0 };
    const zoom = Number(options.zoom || 13);

    if (provider === 'google') {
        return {
            provider,
            type: 'google-embed',
            embedUrl: `https://www.google.com/maps?q=${center.lat},${center.lon}&z=${zoom}&output=embed`,
        };
    }

    if (provider === 'mapbox') {
        return {
            provider,
            type: 'mapbox-style',
            style: options.style || 'mapbox://styles/mapbox/streets-v12',
            center,
            zoom,
        };
    }

    if (provider === 'here') {
        return {
            provider,
            type: 'here-center',
            center,
            zoom,
            mapStyle: options.mapStyle || 'explore.day',
        };
    }

    return {
        provider: 'tomtom',
        type: 'tomtom-center',
        center,
        zoom,
        style: options.style || 'main',
    };
}

export function createRouteOverlay(routeResult) {
    if (!routeResult || typeof routeResult !== 'object') {
        return { type: 'FeatureCollection', features: [] };
    }

    const data = routeResult.data || routeResult;
    const geometry = Array.isArray(data.geometry) ? data.geometry : [];
    const line = geometry
        .map((point) => (point && Number.isFinite(Number(point.lon)) && Number.isFinite(Number(point.lat)) ? [Number(point.lon), Number(point.lat)] : null))
        .filter(Boolean);

    if (line.length < 2) {
        return { type: 'FeatureCollection', features: [] };
    }

    return {
        type: 'FeatureCollection',
        features: [
            {
                type: 'Feature',
                properties: {
                    provider: data.provider || 'unknown',
                    distanceMeters: Number(data.distanceMeters || 0),
                    durationSeconds: Number(data.durationSeconds || 0),
                },
                geometry: {
                    type: 'LineString',
                    coordinates: line,
                },
            },
        ],
    };
}

export async function startSession(options = {}) {
    return call('Navigation.StartSession', options);
}

export async function stopSession(id = null) {
    return call('Navigation.StopSession', id ? { id } : {});
}

export async function getStatus() {
    return call('Navigation.GetStatus', {});
}

export async function upsertGeofences(geofences, options = {}) {
    return call('Navigation.UpsertGeofences', {
        geofences,
        ...options,
    });
}

export async function clearGeofences(ids = null, group = null) {
    return call('Navigation.ClearGeofences', {
        ...(Array.isArray(ids) ? { ids } : {}),
        ...(typeof group === 'string' && group.length > 0 ? { group } : {}),
    });
}

export async function setTrackingProfile(profile) {
    return call('Navigation.SetTrackingProfile', { profile });
}

export { normalizeBridgeResult };

export const location = {
    startSession,
    stopSession,
    getStatus,
    upsertGeofences,
    clearGeofences,
    setTrackingProfile,
    calculateRoute,
    snapToRoad,
    getSpeedLimit,
    processPosition,
    estimateMotion,
    createMapConfig,
    createRouteOverlay,
};

export default location;
