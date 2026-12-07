package claude

import (
	"bufio"
	"os"
	"testing"
	"time"
)

// The fixtures are real output of Claude Code 2.1.332 against a fake API on 127.0.0.1 (CLAUDE_CODE_MAX_RETRIES=1);
// usage_limit.jsonl joins the real `rate_limit_event` of a subscription, its window rejected, and the 429 result (a
// limit of the subscription cannot be provoked on purpose).
func TestClassify(t *testing.T) {
	reset := time.Unix(1796140800, 0).UTC()
	for name, want := range map[string]struct {
		transient bool
		after     *time.Time
	}{
		"500": {true, nil}, "529": {true, nil}, "429": {true, nil}, "network": {true, nil}, "usage_limit": {true, &reset},
		"unknown_model": {false, nil}, "no_login": {false, nil},
	} {
		f, err := os.Open("testdata/" + name + ".jsonl")
		if err != nil {
			t.Fatal(err)
		}
		s := Adapter{}.Stream()
		sc := bufio.NewScanner(f)
		sc.Buffer(make([]byte, 64*1024), 1024*1024)
		for sc.Scan() {
			s.Feed(sc.Bytes())
		}
		f.Close()
		o := s.Outcome()
		if !o.IsError || o.Transient != want.transient || (want.after == nil) != (o.RetryAfter == nil) || (want.after != nil && !o.RetryAfter.Equal(*want.after)) {
			t.Errorf("%s: %+v", name, o)
		}
	}
	if ok, _ := Classify(0, "", "the tests do not pass", nil); ok {
		t.Error("an error that is not the API's is permanent")
	}
}

// WEBU-151: a rejected window earlier in the run makes no later error transient; a 429 after it waits for the reset.
func TestClassifyAfterRateLimit(t *testing.T) {
	limit := `{"type":"rate_limit_event","rate_limit_info":{"status":"rejected","resetsAt":1796140800}}`
	s := Adapter{}.Stream()
	s.Feed([]byte(limit))
	s.Feed([]byte(`{"type":"result","subtype":"error_during_execution","is_error":true,"result":"the tests do not pass"}`))
	if o := s.Outcome(); o.Transient || o.RetryAfter != nil {
		t.Errorf("an error that is not the API's stays permanent after a rate limit: %+v", o)
	}
	if ok, after := Classify(500, "api_error", "API Error: 500", &time.Time{}); !ok || after != nil {
		t.Errorf("a 5xx after a rate limit does not wait for its reset: %v %v", ok, after)
	}
}
