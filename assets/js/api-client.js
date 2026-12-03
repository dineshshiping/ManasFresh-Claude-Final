/*!
 * ManasFresh central API client (browser).
 * - configurable base URL (from <meta name="mf-base-url">)
 * - JSON request/response handling with the {success,message,data,error_code} envelope
 * - cookie session + X-CSRF-Token on mutations (or Bearer token when configured)
 * - request timeout, normalized errors, safe retries ONLY for idempotent requests
 *   (GET/HEAD, or mutations that carry an Idempotency-Key), 401 handling hook
 */
(function (global) {
  'use strict';

  class ApiError extends Error {
    constructor(status, code, message, fieldErrors) {
      super(message || 'Request failed.');
      this.name = 'ApiError';
      this.status = status;
      this.code = code || 'UNKNOWN_ERROR';
      this.fieldErrors = fieldErrors || {};
    }
    get isNetwork() { return this.status === 0; }
  }

  const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
  const RETRYABLE_STATUS = [502, 504];

  class ManasFreshApi {
    /**
     * @param {{baseUrl:string, csrfToken?:string, bearerToken?:string, timeoutMs?:number, maxRetries?:number, onUnauthorized?:(e:ApiError)=>void}} opts
     */
    constructor(opts) {
      if (!opts || !opts.baseUrl) throw new Error('ManasFreshApi: baseUrl is required');
      this.baseUrl = String(opts.baseUrl).replace(/\/+$/, '');
      this.csrfToken = opts.csrfToken || '';
      this.bearerToken = opts.bearerToken || '';
      this.timeoutMs = opts.timeoutMs || 15000;
      this.maxRetries = Number.isInteger(opts.maxRetries) ? opts.maxRetries : 2;
      this.onUnauthorized = typeof opts.onUnauthorized === 'function' ? opts.onUnauthorized : null;
    }

    url(path, query) {
      const u = new URL(this.baseUrl + '/api/' + String(path).replace(/^\/+/, ''));
      if (query) {
        Object.keys(query).forEach((k) => {
          const v = query[k];
          if (v !== undefined && v !== null && v !== '') u.searchParams.set(k, String(v));
        });
      }
      return u.toString();
    }

    static newIdempotencyKey() {
      if (global.crypto && typeof global.crypto.randomUUID === 'function') return 'web-' + global.crypto.randomUUID();
      const a = new Uint8Array(24);
      global.crypto.getRandomValues(a);
      return 'web-' + Array.from(a, (b) => b.toString(16).padStart(2, '0')).join('');
    }

    async request(method, path, options) {
      const o = options || {};
      method = method.toUpperCase();
      const idempotent = method === 'GET' || method === 'HEAD' || Boolean(o.idempotencyKey);
      const url = this.url(path, o.query);
      let attempt = 0;
      for (;;) {
        attempt += 1;
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), o.timeoutMs || this.timeoutMs);
        const headers = { Accept: 'application/json' };
        let body;
        if (o.formData) {
          body = o.formData; // browser sets multipart boundary
        } else if (o.body !== undefined) {
          headers['Content-Type'] = 'application/json';
          body = JSON.stringify(o.body);
        }
        if (method !== 'GET' && method !== 'HEAD' && this.csrfToken && !this.bearerToken) headers['X-CSRF-Token'] = this.csrfToken;
        if (this.bearerToken) headers.Authorization = 'Bearer ' + this.bearerToken;
        if (o.idempotencyKey) headers['Idempotency-Key'] = o.idempotencyKey;
        let res;
        try {
          res = await fetch(url, { method, headers, body, credentials: 'same-origin', signal: controller.signal, cache: 'no-store' });
        } catch (e) {
          clearTimeout(timer);
          const timeout = e && e.name === 'AbortError';
          const err = new ApiError(0, timeout ? 'TIMEOUT' : 'NETWORK_ERROR', timeout ? 'The request timed out. Please try again.' : 'Network error. Check your connection and try again.');
          if (idempotent && attempt <= this.maxRetries) { await sleep(400 * attempt); continue; }
          throw err;
        }
        clearTimeout(timer);
        let payload = null;
        try { payload = await res.json(); } catch (_) { payload = null; }
        if (!payload || typeof payload.success !== 'boolean') {
          if (idempotent && RETRYABLE_STATUS.includes(res.status) && attempt <= this.maxRetries) { await sleep(400 * attempt); continue; }
          throw new ApiError(res.status, 'BAD_RESPONSE', 'Unexpected response from the server.');
        }
        if (!payload.success) {
          const err = new ApiError(res.status, payload.error_code, payload.message, payload.errors);
          if (idempotent && RETRYABLE_STATUS.includes(res.status) && attempt <= this.maxRetries) { await sleep(400 * attempt); continue; }
          if (res.status === 401 && this.onUnauthorized) this.onUnauthorized(err);
          throw err;
        }
        return payload.data;
      }
    }

    get(path, query, opts) { return this.request('GET', path, Object.assign({ query }, opts)); }
    post(path, body, opts) { return this.request('POST', path, Object.assign({ body }, opts)); }
    patch(path, body, opts) { return this.request('PATCH', path, Object.assign({ body }, opts)); }
    delete(path, query, opts) { return this.request('DELETE', path, Object.assign({ query }, opts)); }
    upload(path, formData, opts) { return this.request('POST', path, Object.assign({ formData }, opts)); }
  }

  global.ManasFreshApi = ManasFreshApi;
  global.ManasFreshApiError = ApiError;
})(window);
