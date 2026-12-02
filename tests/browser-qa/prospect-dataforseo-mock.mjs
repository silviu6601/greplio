import http from 'node:http';

const target = {
  title: 'Northside Dental Care',
  address: '100 Main St, Chicago, IL 60601',
  category: 'Dentist',
  rating: { value: 4.7, votes_count: 45 },
  description: null,
  work_hours: { Monday: '09:00-17:00' },
  place_id: 'qa-place-target',
  cid: 'qa-cid-target',
  location: { latitude: 41.88, longitude: -87.63 },
};
const competitors = [
  {
    title: 'Nearby Dental',
    address: '101 Main St, Chicago, IL 60601',
    category: 'Dentist',
    rating: { value: 4.8, votes_count: 80 },
    place_id: 'qa-place-a',
    cid: 'qa-cid-a',
  },
  {
    title: 'Lakeview Dentistry',
    address: '102 Lake St, Chicago, IL 60601',
    category: 'Dentist',
    rating: { value: 4.6, votes_count: 120 },
    place_id: 'qa-place-b',
    cid: 'qa-cid-b',
  },
  {
    title: 'West Loop Dental',
    address: '103 West St, Chicago, IL 60601',
    category: 'Dentist',
    rating: { value: 4.5, votes_count: 70 },
    place_id: 'qa-place-c',
    cid: 'qa-cid-c',
  },
  {
    title: 'Chicago Law Partners',
    address: '104 LaSalle St, Chicago, IL 60601',
    category: 'Law firm',
    rating: { value: 4.9, votes_count: 500 },
    place_id: 'qa-place-law',
    cid: 'qa-cid-law',
  },
];

const response = (result, cost = 0.002) => ({
  status_code: 20000,
  status_message: 'Ok.',
  tasks: [{
    status_code: 20000,
    status_message: 'Ok.',
    cost,
    result,
  }],
});

const server = http.createServer(async (request, responseStream) => {
  responseStream.setHeader('content-type', 'application/json');

  if (request.method === 'GET' && request.url === '/v3/serp/google/locations') {
    responseStream.end(JSON.stringify(response([
      { location_name: 'Chicago,Illinois,United States', location_code: 1016367 },
    ], 0)));
    return;
  }

  let body = '';
  for await (const chunk of request) body += chunk;
  const parsed = body ? JSON.parse(body) : [];
  const keyword = parsed?.[0]?.keyword || '';
  const payload = keyword.toLowerCase().includes('northside')
    ? [target, ...competitors]
    : [target, ...competitors];

  if (request.url?.startsWith('/v3/business_data/business_listings/search/live')) {
    responseStream.end(JSON.stringify(response([payload], 0.01272)));
    return;
  }

  if (request.url?.startsWith('/v3/business_data/google/my_business_info/live')) {
    responseStream.end(JSON.stringify(response([target], 0.0054)));
    return;
  }

  if (request.url?.startsWith('/v3/serp/google/maps/live/advanced')) {
    responseStream.end(JSON.stringify(response([payload], 0.002)));
    return;
  }

  responseStream.statusCode = 404;
  responseStream.end(JSON.stringify({ status_code: 40400, status_message: 'Not found.' }));
});

server.listen(8128, '127.0.0.1', () => {
  console.log('Prospect DataForSEO mock listening on 8128');
});
