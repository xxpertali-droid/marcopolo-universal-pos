// Dependency-free IndexedDB store for offline-first POS data.
// Caches the product catalog, held orders and a sync queue of offline sales,
// and records sync attempts for the connection/sync status UI.

const DB_NAME = 'marcopolo_offline'
const DB_VERSION = 1

let dbPromise = null

function open() {
  if (dbPromise) return dbPromise
  dbPromise = new Promise((resolve, reject) => {
    const req = indexedDB.open(DB_NAME, DB_VERSION)
    req.onupgradeneeded = () => {
      const db = req.result
      if (!db.objectStoreNames.contains('products')) db.createObjectStore('products', { keyPath: 'id' })
      if (!db.objectStoreNames.contains('heldOrders')) db.createObjectStore('heldOrders', { keyPath: 'localId' })
      if (!db.objectStoreNames.contains('orderQueue')) db.createObjectStore('orderQueue', { keyPath: 'clientRef' })
      if (!db.objectStoreNames.contains('syncLog')) db.createObjectStore('syncLog', { keyPath: 'id', autoIncrement: true })
    }
    req.onsuccess = () => resolve(req.result)
    req.onerror = () => reject(req.error)
  })
  return dbPromise
}

async function tx(store, mode, fn) {
  const db = await open()
  return new Promise((resolve, reject) => {
    const t = db.transaction(store, mode)
    const s = t.objectStore(store)
    const result = fn(s)
    t.oncomplete = () => resolve(result && result.result !== undefined ? result.result : result)
    t.onerror = () => reject(t.error)
  })
}

const request = (r) => new Promise((res, rej) => { r.onsuccess = () => res(r.result); r.onerror = () => rej(r.error) })

export const supportsIndexedDB = () => typeof indexedDB !== 'undefined'

// ---- Products (offline catalog) ----
export async function saveProducts(products) {
  const db = await open()
  return new Promise((resolve, reject) => {
    const t = db.transaction('products', 'readwrite')
    const s = t.objectStore('products')
    s.clear()
    for (const p of products) s.put(p)
    t.oncomplete = () => resolve(products.length)
    t.onerror = () => reject(t.error)
  })
}

export async function getProducts() {
  const db = await open()
  return new Promise((resolve, reject) => {
    const t = db.transaction('products', 'readonly')
    const req = t.objectStore('products').getAll()
    req.onsuccess = () => resolve(req.result || [])
    req.onerror = () => reject(req.error)
  })
}

// ---- Held orders (offline) ----
export async function saveHeldOrders(list) {
  const db = await open()
  return new Promise((resolve, reject) => {
    const t = db.transaction('heldOrders', 'readwrite')
    const s = t.objectStore('heldOrders')
    s.clear()
    for (const h of list) s.put(h)
    t.oncomplete = () => resolve(list.length)
    t.onerror = () => reject(t.error)
  })
}

export async function getHeldOrders() {
  const db = await open()
  return new Promise((resolve, reject) => {
    const t = db.transaction('heldOrders', 'readonly')
    const req = t.objectStore('heldOrders').getAll()
    req.onsuccess = () => resolve(req.result || [])
    req.onerror = () => reject(req.error)
  })
}

export async function addHeldOrder(order) {
  const localId = `local-${Date.now()}-${Math.random().toString(36).slice(2, 7)}`
  const db = await open()
  await new Promise((resolve, reject) => {
    const t = db.transaction('heldOrders', 'readwrite')
    t.objectStore('heldOrders').put({ ...order, localId })
    t.oncomplete = () => resolve()
    t.onerror = () => reject(t.error)
  })
  return localId
}

export async function removeHeldOrder(localId) {
  const db = await open()
  await new Promise((resolve, reject) => {
    const t = db.transaction('heldOrders', 'readwrite')
    t.objectStore('heldOrders').delete(localId)
    t.oncomplete = () => resolve()
    t.onerror = () => reject(t.error)
  })
}

// ---- Offline order queue (sales completed while offline, awaiting sync) ----
export async function queueOrder(order) {
  const db = await open()
  await new Promise((resolve, reject) => {
    const t = db.transaction('orderQueue', 'readwrite')
    t.objectStore('orderQueue').put(order)
    t.oncomplete = () => resolve()
    t.onerror = () => reject(t.error)
  })
  return order.clientRef
}

export async function getQueuedOrders() {
  const db = await open()
  return new Promise((resolve, reject) => {
    const t = db.transaction('orderQueue', 'readonly')
    const req = t.objectStore('orderQueue').getAll()
    req.onsuccess = () => resolve(req.result || [])
    req.onerror = () => reject(req.error)
  })
}

export async function removeQueuedOrder(clientRef) {
  const db = await open()
  await new Promise((resolve, reject) => {
    const t = db.transaction('orderQueue', 'readwrite')
    t.objectStore('orderQueue').delete(clientRef)
    t.oncomplete = () => resolve()
    t.onerror = () => reject(t.error)
  })
}

// ---- Sync log (connection/sync status) ----
export async function logSync(entry) {
  const db = await open()
  await new Promise((resolve, reject) => {
    const t = db.transaction('syncLog', 'readwrite')
    t.objectStore('syncLog').add({ ...entry, ts: new Date().toISOString() })
    t.oncomplete = () => resolve()
    t.onerror = () => reject(t.error)
  })
}

export async function getSyncLog(limit = 10) {
  const db = await open()
  return new Promise((resolve, reject) => {
    const t = db.transaction('syncLog', 'readonly')
    const req = t.objectStore('syncLog').getAll()
    req.onsuccess = () => resolve((req.result || []).slice(-limit).reverse())
    req.onerror = () => reject(req.error)
  })
}

export async function clearSyncLog() {
  const db = await open()
  await new Promise((resolve, reject) => {
    const t = db.transaction('syncLog', 'readwrite')
    t.objectStore('syncLog').clear()
    t.oncomplete = () => resolve()
    t.onerror = () => reject(t.error)
  })
}

export { request as _request }
