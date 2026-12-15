// SPDX-License-Identifier: AGPL-3.0-only
//
// The bike parking the harvest counted round a station, in the drawer's words
// (docs/specs/coverage-provider.md §3, §5).
import test from 'node:test';
import assert from 'node:assert/strict';
import { stationParking, stationParkingText } from '../../assets/map/osm-tags.js';

const D = {
  parkingRacksOnlyOne: 'Racks only: 1 place', parkingRacksOnly: 'Racks only: {n} places',
  parkingAlsoOneRack: 'also 1 rack area', parkingAlsoRacks: 'also {n} rack areas',
  parkingSomeCovered: 'some covered', parkingAllCovered: 'all covered',
  parkingSpaces: '{n} spaces', parkingSpacesAtLeast: 'at least {n} spaces',
  parkingSpacesInAll: '{n} spaces in all', parkingSpacesInAllAtLeast: 'at least {n} spaces in all',
  parkingGuarded: 'guarded storage', parkingIndoor: 'indoor storage', parkingLockers: 'lockers',
};

test('Hoorn: the indoor storage leads, the racks follow, the spaces close', () => {
  const p = stationParking({'cc:bike_parking': '7', 'cc:bike_parking_capacity': '2816', 'cc:bike_parking_covered': '3',
    'cc:bike_parking_indoor': '1', 'cc:bike_parking_kinds': 'open;covered;indoor'});
  assert.deepEqual(p, {places: 7, spaces: 2816, atLeast: false, covered: 3, guarded: 0, indoor: 1, lockers: 0, kinds: ['open', 'covered', 'indoor']});
  assert.equal(stationParkingText(p, D, 'en'), 'Indoor storage · also 6 rack areas, some covered · 2,816 spaces in all');
});

test('a station with racks alone says so', () => {
  assert.equal(stationParkingText(stationParking({'cc:bike_parking': '3', 'cc:bike_parking_capacity': '450',
    'cc:bike_parking_kinds': 'open'}), D, 'en'), 'Racks only: 3 places · 450 spaces');
  assert.equal(stationParkingText(stationParking({'cc:bike_parking': '1', 'cc:bike_parking_capacity': '50+',
    'cc:bike_parking_kinds': 'covered'}), D, 'en'), 'Racks only: 1 place, all covered · at least 50 spaces');
  assert.equal(stationParkingText(stationParking({'cc:bike_parking': '2'}), D, 'en'), 'Racks only: 2 places');
});

test('every secure kind is named, and secure places alone need no racks part', () => {
  assert.equal(stationParkingText(stationParking({'cc:bike_parking': '5', 'cc:bike_parking_capacity': '2880',
    'cc:bike_parking_guarded': '1', 'cc:bike_parking_indoor': '1', 'cc:bike_parking_lockers': '2',
    'cc:bike_parking_kinds': 'open;indoor;guarded;lockers'}), D, 'en'),
  'Guarded storage · indoor storage · lockers · also 1 rack area · 2,880 spaces in all');
  assert.equal(stationParkingText(stationParking({'cc:bike_parking': '1', 'cc:bike_parking_capacity': '500',
    'cc:bike_parking_indoor': '1', 'cc:bike_parking_kinds': 'indoor'}), D, 'en'), 'Indoor storage · 500 spaces');
});

test('no count, a zero or a value we cannot read gives no row, and counts never pass the places', () => {
  assert.equal(stationParking({}), null);
  assert.equal(stationParking({'cc:bike_parking': '0'}), null);
  assert.equal(stationParking({'cc:bike_parking': 'many'}), null);
  assert.equal(stationParkingText(null, D, 'en'), null);
  assert.equal(stationParking({'cc:bike_parking': '2', 'cc:bike_parking_capacity': 'lots'}).spaces, null);
  const p = stationParking({'cc:bike_parking': '2', 'cc:bike_parking_lockers': '9', 'cc:bike_parking_indoor': '1'});
  assert.equal(p.lockers, 2);
  assert.equal(stationParkingText(p, D, 'en'), 'Indoor storage · lockers');
});
