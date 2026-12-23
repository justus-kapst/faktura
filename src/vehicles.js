// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

/** Categories whose costs usually belong to one vehicle */
const VEHICLE_CATEGORY = 'vehicle'
/** ... and those that may: parking and tolls on a trip, leasing, insurance */
const POSSIBLE = ['travel', 'rent', 'insurance']

/**
 * @param {string} category category of an expense line
 * @return {boolean} whether the line should say which vehicle it is for
 */
export function wantsVehicle(category) {
	return category === VEHICLE_CATEGORY
}

/**
 * @param {{category: string, vehicle?: ?string}} line expense line
 * @return {boolean} whether the vehicle is offered for the line
 */
export function offersVehicle(line) {
	return wantsVehicle(line.category) || POSSIBLE.includes(line.category) || !!line.vehicle
}

/** @param {{plate: string, name: ?string}} vehicle vehicle of the server */
export function vehicleLabel(vehicle) {
	return vehicle.name ? `${vehicle.plate} · ${vehicle.name}` : vehicle.plate
}

/**
 * Whether two plates mean the same vehicle, as the server sees it:
 * "b ab123" is "B-AB 123", but "BA-B 123" is another one.
 *
 * @param {string} a licence plate
 * @param {string} b licence plate
 */
export function samePlate(a, b) {
	const groups = (plate) => (plate.toUpperCase().match(/\p{L}+|\p{N}+/gu) ?? []).join(' ')
	return groups(a) === groups(b)
}

/**
 * Letters and digits only, to find a plate however it is typed.
 *
 * @param {string} plate licence plate
 */
export function plateKey(plate) {
	return plate.toUpperCase().replace(/[^\p{L}\p{N}]/gu, '')
}
