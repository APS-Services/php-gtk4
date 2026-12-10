// What CSS-syntax text has to pass before GTK's parser gets it (css_bytes(), declared in
// php_gtk4.h).
#include "php_gtk4.h"

#include <array>

namespace phpgtk {

namespace {

// gtkcsstokenizer.c's character classes, byte by byte as there: a newline
bool is_newline(char c) {
  return c == '\n' || c == '\r' || c == '\f';
}
// whitespace: a newline, tab or space
bool is_whitespace(char c) {
  return is_newline(c) || c == '\t' || c == ' ';
}
// a byte that starts a name: a letter, `_`, or any byte of a multi-byte character
bool is_name_start(char c) {
  return (static_cast<unsigned char>(c) & 0x80) != 0 || g_ascii_isalpha(c) || c == '_';
}
// a byte inside a name: also a digit or `-`
bool is_name(char c) {
  return is_name_start(c) || g_ascii_isdigit(c) || c == '-';
}
// what makes an unquoted url() a bad one (GTK's list, 0x0E and 0x1F but not between them)
bool is_non_printable(char c) {
  const auto u = static_cast<unsigned char>(c);
  return u <= 0x08 || u == 0x0B || u == 0x0E || u == 0x1F || u == 0x7F;
}

// GTK's CSS tokenizer (gtkcsstokenizer.c as of GTK 4.18, the one GtkCssProvider and the render node
// parser share), reduced to what decides where a block opens and closes. A naive count of brackets
// is not enough: a `)` inside a string, comment, escape or unquoted url() closes nothing, and text
// that puts one between two levels would hide nesting from the count while GTK still recursed. So
// this steps over every token as GTK reads it - an escape, a multi-byte character (by its lead
// byte, as g_utf8_next_char() does even on invalid UTF-8) and `url(` included - and only then
// counts. Where GTK reads a byte past the end of its buffer, this stops at the end instead. GTK's
// parser matches a closer against the innermost open block only and treats any other closer as a
// plain token, so a mismatched one is ignored here too.
class Scanner {
 public:
  Scanner(const char *data, std::size_t size) : text(data), length(size) {}

  // false as soon as a block opens deeper than max_css_nesting
  bool within_limit() {
    while (pos < length) {
      if (!token()) return false;
    }
    return true;
  }

 private:
  const char *text;
  std::size_t length;
  std::size_t pos = 0;
  std::array<char, max_css_nesting> closers{};  // the closer each open block waits for
  std::size_t depth = 0;

  // bytes left from the current position, and the byte `k` past it ('\0' past the end)
  [[nodiscard]] std::size_t remaining() const { return length - pos; }
  [[nodiscard]] char at(std::size_t k) const { return pos + k < length ? text[pos + k] : '\0'; }

  // gtk_css_tokenizer_consume_char(): a newline (CR LF as one), else one UTF-8 character
  void consume_char() {
    if (text[pos] == '\r' && at(1) == '\n') {
      pos += 2;
    } else {
      // not std::min(): windows.h makes min a macro
      const std::size_t next =
          pos + static_cast<std::size_t>(g_utf8_skip[static_cast<guchar>(text[pos])]);
      pos = next < length ? next : length;
    }
  }

  // a backslash that starts an escape: not one before a newline (one at the very end does)
  [[nodiscard]] bool valid_escape() const {
    return remaining() > 0 && text[pos] == '\\' && (remaining() == 1 || !is_newline(text[pos + 1]));
  }

  // gtk_css_tokenizer_has_identifier(): whether a name starts here
  [[nodiscard]] bool has_identifier() const {
    std::size_t k = 0;
    if (remaining() == 0) return false;
    if (text[pos] == '-') {
      if (remaining() == 1) return false;
      if (text[pos + 1] == '-') return true;
      k = 1;
    }
    const char c = text[pos + k];
    if (is_name_start(c)) return true;
    if (c != '\\') return false;
    return pos + k + 1 == length || !is_newline(text[pos + k + 1]);
  }

  // gtk_css_tokenizer_has_number(): whether a number starts here
  [[nodiscard]] bool has_number() const {
    std::size_t k = 0;
    if (remaining() == 0) return false;
    if (text[pos] == '-' || text[pos] == '+') {
      if (++k == remaining()) return false;
    }
    if (text[pos + k] == '.') {
      if (++k == remaining()) return false;
    }
    return g_ascii_isdigit(text[pos + k]);
  }

  // gtk_css_tokenizer_read_escape(), from the backslash: the code point it stands for
  gunichar read_escape() {
    pos++;
    gunichar value = 0;
    int digits = 0;
    for (; digits < 6 && pos < length && g_ascii_isxdigit(text[pos]); digits++, pos++) {
      value = value * 16 + static_cast<gunichar>(g_ascii_xdigit_value(text[pos]));
    }
    if (digits == 0) {
      if (pos == length) return 0xFFFD;
      value = g_utf8_get_char_validated(text + pos, static_cast<gssize>(remaining()));
      if (value == static_cast<gunichar>(-1) || value == static_cast<gunichar>(-2)) value = 0;
      consume_char();
    } else if (pos < length && is_whitespace(text[pos])) {
      pos++;
    }
    if (g_unichar_validate(value) == FALSE || g_unichar_type(value) == G_UNICODE_SURROGATE) {
      return 0xFFFD;
    }
    return value;
  }

  // gtk_css_tokenizer_read_name(): true when the name is "url" in any ASCII case. GTK compares the
  // name as a C string, so a NUL an escape put in ends it.
  bool read_name() {
    std::array<gunichar, 4> head{};
    std::size_t n = 0;
    const auto append = [&](gunichar c) {
      if (n < head.size()) head.at(n) = c;
      n++;
    };
    do {
      if (text[pos] == '\\') {
        if (valid_escape()) {
          append(read_escape());
        } else {
          pos++;  // a backslash before a newline: both go, the name goes on
          if (pos == length) {
            append(0xFFFD);
            break;
          }
          if (!is_newline(text[pos])) append(static_cast<guchar>(text[pos]));
          consume_char();
        }
      } else if (is_name(text[pos])) {
        append(static_cast<guchar>(text[pos]));  // a multi-byte one never matches anyway
        consume_char();
      } else {
        break;
      }
    } while (pos < length);
    return n >= 3 && g_ascii_tolower(static_cast<gchar>(head[0])) == 'u' && head[0] < 0x80 &&
           g_ascii_tolower(static_cast<gchar>(head[1])) == 'r' && head[1] < 0x80 &&
           g_ascii_tolower(static_cast<gchar>(head[2])) == 'l' && head[2] < 0x80 &&
           (n == 3 || head[3] == 0);
  }

  // gtk_css_tokenizer_read_bad_url(): the rest of a malformed url(), to its `)`
  void read_bad_url() {
    while (pos < length && text[pos] != ')') {
      if (valid_escape()) {
        read_escape();
      } else {
        consume_char();
      }
    }
    if (pos < length) pos++;
  }

  // gtk_css_tokenizer_read_url(): an unquoted url( ... ) is one token, no block
  void read_url() {
    while (pos < length && is_whitespace(text[pos])) pos++;
    while (pos < length) {
      const char c = text[pos];
      if (c == ')') {
        pos++;
        return;
      }
      if (is_whitespace(c)) {
        while (pos < length && is_whitespace(text[pos])) pos++;
        if (pos < length && text[pos] == ')') {
          pos++;
        } else if (pos < length) {
          read_bad_url();
        }
        return;
      }
      if (is_non_printable(c) || c == '"' || c == '\'' || c == '(' ||
          (c == '\\' && !valid_escape())) {
        read_bad_url();
        return;
      }
      if (valid_escape()) {
        read_escape();
      } else {
        consume_char();
      }
    }
  }

  // gtk_css_tokenizer_read_ident_like(): a name, a function (a block) or an unquoted url()
  bool read_ident_like() {
    const bool url = read_name();
    if (pos == length || text[pos] != '(') return true;
    pos++;
    if (url) {
      std::size_t k = pos;
      while (k < length && is_whitespace(text[k])) k++;
      if (k == length || (text[k] != '"' && text[k] != '\'')) {
        read_url();
        return true;
      }
    }
    return open(')');  // a function token
  }

  // the ASCII digits from here
  void skip_digits() {
    while (pos < length && g_ascii_isdigit(text[pos])) pos++;
  }

  // gtk_css_tokenizer_read_numeric(): a number with its unit or percent sign
  void read_numeric() {
    if (text[pos] == '-' || text[pos] == '+') pos++;
    skip_digits();
    if (at(0) == '.' && g_ascii_isdigit(at(1))) {
      pos++;
      skip_digits();
    }
    if ((at(0) == 'e' || at(0) == 'E') &&
        (g_ascii_isdigit(at(1)) || ((at(1) == '+' || at(1) == '-') && g_ascii_isdigit(at(2))))) {
      pos += 2;  // the e and the sign or first digit
      skip_digits();
    }
    if (has_identifier()) {
      read_name();
    } else if (pos < length && text[pos] == '%') {
      pos++;
    }
  }

  // gtk_css_tokenizer_read_string(): a quoted string, from its quote
  void read_string() {
    const char quote = text[pos++];
    while (pos < length) {
      const char c = text[pos];
      if (c == quote) {
        pos++;
        return;
      }
      if (c == '\\') {
        if (remaining() == 1) {
          pos++;
          return;
        }
        if (is_newline(text[pos + 1])) {
          pos++;
          consume_char();
        } else {
          read_escape();
        }
      } else if (is_newline(c)) {
        return;  // an unescaped newline ends it, as a bad string
      } else {
        consume_char();
      }
    }
  }

  // gtk_css_tokenizer_read_comment(): a comment, from its `/*`
  void read_comment() {
    pos += 2;
    while (pos < length) {
      if (text[pos] == '*' && at(1) == '/') {
        pos += 2;
        return;
      }
      consume_char();
    }
  }

  // a block opens; false when that is one level too deep
  bool open(char closer) {
    if (depth == max_css_nesting) return false;
    closers.at(depth++) = closer;
    return true;
  }

  // a closer ends the innermost block if it is that block's own
  void close(char closer) {
    if (depth > 0 && closers.at(depth - 1) == closer) depth--;
  }

  // gtk_css_tokenizer_read_token(): false when a block opened one level too deep
  bool token() {
    const char c = text[pos];
    if (c == '/' && at(1) == '*') {
      read_comment();
      return true;
    }
    switch (c) {
      case '"':
      case '\'':
        read_string();
        return true;
      case '#':
        pos++;
        if (pos < length && (is_name(text[pos]) || valid_escape())) read_name();
        return true;
      case '@':
        pos++;
        if (has_identifier()) read_name();
        return true;
      case '(':
        pos++;
        return open(')');
      case '[':
        pos++;
        return open(']');
      case '{':
        pos++;
        return open('}');
      case ')':
      case ']':
      case '}':
        pos++;
        close(c);
        return true;
      case '+':
      case '.':
        if (has_number()) {
          read_numeric();
        } else {
          pos++;
        }
        return true;
      case '-':
        if (remaining() > 1 && has_number()) {
          read_numeric();
        } else if (at(1) == '-' && at(2) == '>') {
          pos += 3;
        } else if (has_identifier()) {
          return read_ident_like();
        } else {
          pos++;
        }
        return true;
      case '<':
        pos += (at(1) == '!' && at(2) == '-' && at(3) == '-') ? 4 : 1;
        return true;
      case '\\':
        if (valid_escape()) return read_ident_like();
        pos++;
        return true;
      default:
        if (g_ascii_isdigit(c)) {
          read_numeric();
          return true;
        }
        if (is_name_start(c)) return read_ident_like();
        consume_char();
        return true;
    }
  }
};

}  // namespace

// php_gtk4.h: `text` checked, as GBytes with a NUL after them, or nullptr with a ValueError
GBytes *css_bytes(const zend_string *text, uint32_t arg) {
  const char *data = ZSTR_VAL(text);
  const std::size_t length = ZSTR_LEN(text);
  if (!Scanner(data, length).within_limit()) {
    zend_argument_value_error(arg, "must not nest blocks more than %zu deep", max_css_nesting);
    return nullptr;
  }
  // a lead byte whose sequence runs past the end (g_utf8_skip[] is at most 6)
  for (std::size_t i = length > 5 ? length - 5 : 0; i < length; i++) {
    if (static_cast<std::size_t>(g_utf8_skip[static_cast<guchar>(data[i])]) > length - i) {
      zend_argument_value_error(arg, "must not end in an incomplete UTF-8 character");
      return nullptr;
    }
  }
  // the zend_string's own terminating NUL comes along, outside the slice GTK sees
  GBytes *whole = g_bytes_new(data, length + 1);
  GBytes *bytes = g_bytes_new_from_bytes(whole, 0, length);
  g_bytes_unref(whole);
  return bytes;
}

}  // namespace phpgtk
