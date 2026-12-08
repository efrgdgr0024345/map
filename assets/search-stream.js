/* Read the planner's newline-delimited progress and result frames. */
window.NextstopSearchStream = async function (response, { onProgress, onTrace } = {}) {
  const reader = response.body.getReader();
  const decoder = new TextDecoder();
  let pending = '', result, error;
  const accept = line => {
    if (!line.trim()) return;
    const event = JSON.parse(line);
    if (event.progress) onProgress?.(event.progress);
    if (event.trace) onTrace?.(event.trace);
    if (event.result) result = event.result;
    if (event.error) error = event.error;
  };
  try {
    for (;;) {
      const { value, done } = await reader.read();
      if (done) { accept(pending + decoder.decode()); break; }
      pending += decoder.decode(value, { stream: true });
      let end;
      while ((end = pending.indexOf('\n')) !== -1) {
        accept(pending.slice(0, end));
        pending = pending.slice(end + 1);
      }
    }
  } finally { reader.releaseLock(); }
  if (error) throw new Error(error);
  if (!result) throw new Error('The search ended before a result arrived. Please try again.');
  return result;
};
