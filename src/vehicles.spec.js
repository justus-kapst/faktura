// SPDX-FileCopyrightText: 2026 Klaus Fischer
// SPDX-License-Identifier: AGPL-3.0-or-later

import { describe, expect, it } from 'vitest'
import { offersVehicle, plateKey, samePlate, vehicleLabel, wantsVehicle } from './vehicles.js'

describe('vehicles', () => {
	it('asks for the vehicle of vehicle costs only, and offers it where it may fit', () => {
		expect(wantsVehicle('vehicle')).toBe(true)
		expect(wantsVehicle('insurance')).toBe(false)
		expect(offersVehicle({ category: 'insurance' })).toBe(true)
		expect(offersVehicle({ category: 'office' })).toBe(false)
		expect(offersVehicle({ category: 'office', vehicle: 'B-AB 123' })).toBe(true)
	})

	it('shows plate and name, and finds a plate however it is typed', () => {
		expect(vehicleLabel({ plate: 'B-AB 123', name: 'VW Crafter' })).toBe('B-AB 123 · VW Crafter')
		expect(vehicleLabel({ plate: 'B-AB 123', name: null })).toBe('B-AB 123')
		expect(plateKey('b-ab 123')).toBe('BAB123')
		expect(plateKey('MÜ-X 1')).toBe('MÜX1')
		expect(samePlate('b ab123', 'B-AB 123')).toBe(true)
		expect(samePlate('BA-B 123', 'B-AB 123')).toBe(false)
	})
})
