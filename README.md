# BibleGet I/O service endpoints
There are 3 API endpoints for the BibleGet I/O project, reachable at the URL https://query.bibleget.io. The first official release on GitHub was v2.4. Since then, the v2 endpoints (currently at v2.9) have also become reachable at the URL https://query.bibleget.io/v2/.

Starting with the v3 release, the v2 endpoints will ONLY be available at https://query.bibleget.io/v2/, the v3 endpoints will ONLY be available at https://query.bibleget.io/v3/, and NO endpoints will be available at https://query.bibleget.io . This way it will be become clear which version of the endpoint is being used. Any significant changes that would break functionality in a plugin or application will only be applied between major versions, in order to allow plugins or applications to handle the versioning and avoid breaking functionality.

Along with the information provided below, Swaggerhub documentation [can be found here](https://www.bibleget.io/swaggerdocs/dist/) (kudos to @MichaelRShelton for generating the docs from the Swagger docker image).

***Code quality and Endpoint validity***
| Main branch | Development branch | OpenAPI validation |
| :---------: | :----------------: | :----------------: |
| [![CodeFactor](https://www.codefactor.io/repository/github/bibleget-i-o/endpoint/badge/master)](https://www.codefactor.io/repository/github/bibleget-i-o/endpoint/overview/master) | [![CodeFactor](https://www.codefactor.io/repository/github/bibleget-i-o/endpoint/badge/development)](https://www.codefactor.io/repository/github/bibleget-i-o/endpoint/overview/development) | [![OpenAPI](https://validator.swagger.io/validator?url=https://raw.githubusercontent.com/BibleGet-I-O/endpoint/master/openapi.json)](https://validator.swagger.io/validator?url=https://raw.githubusercontent.com/BibleGet-I-O/endpoint/master/openapi.json) |

## Architecture (v3)

The v3 codebase is built on PHP-FIG PSR standards and follows a modern, standards-compliant architecture:

| Standard | Implementation | Purpose |
|----------|---------------|---------|
| [PSR-4](https://www.php-fig.org/psr/psr-4/) | Composer autoloading (`BibleGet\Api\` &rarr; `src/`) | Class autoloading |
| [PSR-7](https://www.php-fig.org/psr/psr-7/) | [nyholm/psr7](https://github.com/Nyholm/psr7) | HTTP message interfaces |
| [PSR-15](https://www.php-fig.org/psr/psr-15/) | Custom handlers and middleware | Request handlers and middleware |
| [PSR-17](https://www.php-fig.org/psr/psr-17/) | [nyholm/psr7](https://github.com/Nyholm/psr7) (`Psr17Factory`) | HTTP factory interfaces |
| [PSR-3](https://www.php-fig.org/psr/psr-3/) | [monolog/monolog](https://github.com/Seldaek/monolog) | Logging |
| [RFC 9457](https://www.rfc-editor.org/rfc/rfc9457) | Custom exception hierarchy | `application/problem+json` error responses |

All requests are routed through a single front controller (`public/index.php`) via a PSR-15 middleware pipeline:

1. **ErrorHandlingMiddleware** &mdash; catches all exceptions and returns RFC 9457 `application/problem+json` responses
2. **LoggingMiddleware** &mdash; logs request/response details via Monolog
3. **Handler** &mdash; the endpoint-specific PSR-15 request handler

Response emission is handled by [laminas/laminas-httphandlerrunner](https://github.com/laminas/laminas-httphandlerrunner) (`SapiEmitter`).

### v3 Routes

| Route | Handler | Description |
|-------|---------|-------------|
| `/v3/quote` | `QuoteHandler` | Bible quote retrieval |
| `/v3/metadata/biblebooks` | `MetadataHandler` | Book names in 25+ languages |
| `/v3/metadata/bibleversions` | `MetadataHandler` | Available Bible versions |
| `/v3/metadata/versionindex` | `MetadataHandler` | Chapter/verse indexes |
| `/v3/search` | `KeywordSearchHandler` | Keyword search (legacy alias for `/v3/search/keyword`) |
| `/v3/search/keyword` | `KeywordSearchHandler` | Full-text keyword search with stemming |
| `/v3/search/semantic` | `SemanticSearchHandler` | Natural-language semantic search via verse embeddings |
| `/v3/search/similar` | `SimilarSearchHandler` | Find verses similar to a given reference |
| `/v3/search/hybrid` | `HybridSearchHandler` | Keyword + semantic search fused with Reciprocal Rank Fusion |

### Testing & CI

- **PHPUnit 13** with Unit, Integration (MySQL), and Server (HTTP) test suites
- **PHPStan** level 10 static analysis
- **GitHub Actions** CI runs all test suites and static analysis on pull requests

## /v3/quote
This is the main API endpoint for all queries for biblical texts and quotes, reachable at the URL https://query.bibleget.io/v3/quote.

Both `GET` and `POST` requests are supported. The endpoint is [CORS enabled](https://www.w3.org/wiki/CORS_Enabled), which means that ajax requests can be made directly against the endpoint without getting cross-domain restriction errors. [HSTS](https://en.wikipedia.org/wiki/HTTP_Strict_Transport_Security) is enforced on the whole BibleGet server, both for the website and the API endpoints, so only the `https` protocol can be used for requests. Since the certificate used on the server is a **Let's Encrypt issued certificate**, it should be recognized by most platforms, this is not however the case for many **Java runtimes** in which the `keystore` often does **not** have a copy of the **Let's Encrypt CA or Intermediate certificate** ([see here](https://stackoverflow.com/a/34111150/394921)). In these cases, it may be necessary for the application to ensure that a copy of the Let's Encrypt CA or Intermediate certificate is installed to the keystore in order for valid requests to be made to the BibleGet API endpoint.

For the time being, authorization is not required to access the endpoint. However anyone who intends on using the endpoint is requested to use the `appid` parameter explained below in order to identify the source of the requests to the endpoint. And especially for web-based tools (apps, plugins), it is very important to use some kind of cache mechanism, in order to avoid unnecessary repeated requests to the API endpoint. Restrictions on the maximum amount of requests permitted daily from any given IP address or web host are enforced. 

Think of this scenario: you create a web page that makes an AJAX request for a Bible quote and displays the result. But anyone on the internet can reach this web page. And in just one day, 300 people happen to open that web page for one reason or another. Every time the web page is opened, whether by actual people or by internet crawlers, the page makes an AJAX request to the BibleGet API endpoint just to display the same exact Bible verse every time. So in one day, 300 requests were made to the API endpoint from the same page for the same Bible verse. This is an irresponsible usage of the endpoint. If the web page used a form of local storage, it could store the data retrieved from the API endpoint in local storage. This way when anyone (whether an actual person or a web crawler) accesses the page, the Bible quote will be retrieved from local storage first, and if it not present in local storage it will be retrieved from the API endpoint and saved to local storage. This is not as necessary for desktop applications, where it is usually just one person using the desktop application, it would be very rare for anyone to make 100 requests in one day for the same Bible verse in a desktop application. However this danger does very well exist for web pages.

Types of data that can be returned from the API endpoint are `JSON`, `XML`, and `HTML`.

### PARAMETERS
* **`query`**: *(required)* should contain the reference for the Bible quote. There is no default value, this parameter must be provided. The reference must use standard notation, whether colon notation (`Jn 3:16,18`: colon between chapter and verse, comma between verses) or comma notation (`Jn 3,16.18`: comma between chapter and verse, dot between verses), e.g. `John3:16` or `Giovanni3,16`; see the page [Citation Notation](https://github.com/BibleGet-I-O/endpoint/wiki/Citation-Notation) for more information. The endpoint does check for the validity and correctness of the Bible reference, and will return error messages for badly formed references, however the application forming the request should also do validity checking in order to prevent bad requests from even reaching the server. This will help keep unnecessary load off of the server. The source code of the endpoint can be inspected for the REGEX checks that are used to check the validity of the Bible references, as can the source code of the official apps for **WordPress**, for **Google Docs**, for **Microsoft Word**, for **Open Office** and for **LibreOffice**.
* **`version`**: *(optional)* the version of the Bible to retrieve the quote from, default value `CEI2008` (the Italian version of the Catholic Episcopal Conference).  With this parameter you can specify the biblical version you want to retrieve the quote from. You can also specify several versions as a comma separated list, for example to compare multiple versions of the biblical texts. The possible values should be retrieved via the `/v3/metadata` API endpoint.
* **`return`**: *(optional)* the format in which the structured data should be returned, default value `json`. This parameter takes one of three values: `json`, `xml`, or `html`. Rather than using this parameter, it is recommended to set the **`Accept`** header to the desired type for the response data. The **Accept** header can be set to **`application/json`**, **`application/xml`**, or **`text/html`**.
* **`appid`**: *(required)* identifies the application generating the request. For the time being, there is no kind of registration required for authorization with api keys and secrets. Requests can be made freely to the endpoint, which for now is completely open. However responsible usage of the endpoint is required, such as filtering for valid Bible references and using cache to avoid multiple requests for the same Bible reference. In order to help understand and monitor the usage of the endpoint by various applications, the `appid` parameter is required to know where the request is coming from. This will also be useful for the statistics of the requests made to the service endpoint. Using this parameter can be considered the basic registering mechanism for applications that make use of the service endpoint.
* **`pluginversion`**: *(optional)* lets the engine know which version of a plugin is being used to generate the request (the plugin being indicated in the `appid` parameter). Seeing that this is a project in development, and the plugins are developing together with it, in order to maintain the highest compatibility and quality assurance it is useful to know which “version” of a plugin is being used to generate the request. If for example a plugin version becomes incompatible, the engine will better determine how to handle a request coming from an outdated plugin.
* **`domain`**: *(optional)* identifies the domain from which a request is being generated. This is useful for requests that come from websites, as is the case with the **WordPress plugin**. This can help identify which websites are actively using the API endpoint. This also helps monitor usage of the endpoint, seeing that there is no kind of registration required for usage of the endpoint.
* **`preferorigin`**: *(optional)* available as of Endpoint version 3.0, can have a value of `GREEK` or `HEBREW`. If set, will retrieve the verses based on the GREEK original text or the HEBREW original text when there are multiple possibilities. This occurs often in Catholic versions of the Bible for certain Books and chapters (e.g. Esther).

### STRUCTURE OF THE RETURNED DATA
I will only take into consideration, for sake of simplicity, the structure of JSON data.

An example of data returned from the query `https://query.bibleget.io/v3/quote?query=Mt1,1-5&version=NABRE`:

```javascript
{"results":[{"testament":2,"section":5,"book":"Matthew","chapter":1,"versedescr":null,"verse":"1","verseequiv":null,"verseorigin":null,"text":" The book of the genealogy of Jesus Christ, the son of David, the son of Abraham.","title1":"","title2":"","title3":"","version":"NABRE","bookabbrev":"Mt","booknum":46,"univbooknum":"47","originalquery":"Mt1,1-5"},{"testament":2,"section":5,"book":"Matthew","chapter":1,"versedescr":null,"verse":"2","verseequiv":null,"verseorigin":null,"text":" Abraham became the father of Isaac, Isaac the father of Jacob, Jacob the father of Judah and his brothers. ","title1":"","title2":"","title3":"","version":"NABRE","bookabbrev":"Mt","booknum":46,"univbooknum":"47","originalquery":"Mt1,1-5"},{"testament":2,"section":5,"book":"Matthew","chapter":1,"versedescr":null,"verse":"3","verseequiv":null,"verseorigin":null,"text":"Judah became the father of Perez and Zerah, whose mother was Tamar. Perez became the father of Hezron, Hezron the father of Ram, ","title1":"","title2":"","title3":"","version":"NABRE","bookabbrev":"Mt","booknum":46,"univbooknum":"47","originalquery":"Mt1,1-5"},{"testament":2,"section":5,"book":"Matthew","chapter":1,"versedescr":null,"verse":"4","verseequiv":null,"verseorigin":null,"text":" Ram the father of Amminadab. Amminadab became the father of Nahshon, Nahshon the father of Salmon, ","title1":"","title2":"","title3":"","version":"NABRE","bookabbrev":"Mt","booknum":46,"univbooknum":"47","originalquery":"Mt1,1-5"},{"testament":2,"section":5,"book":"Matthew","chapter":1,"versedescr":null,"verse":"5","verseequiv":null,"verseorigin":null,"text":" Salmon the father of Boaz, whose mother was Rahab. Boaz became the father of Obed, whose mother was Ruth. Obed became the father of Jesse, ","title1":"","title2":"","title3":"","version":"NABRE","bookabbrev":"Mt","booknum":46,"univbooknum":"47","originalquery":"Mt1,1-5"}],"errors":[],"info":{"ENDPOINT_VERSION":"v4.0.0","detectedNotation":"EUROPEAN","bibleVersionsInfo":{"NABRE":"New American Bible - Revised Edition|2011|en|1|CATHOLIC|United States Conference of Catholic Bishops|"}}}
```

* **`results`**: an array containing the data associated with the single verses of the requested Bible quote:
  * **`testament`**: will have a value of `1` = *Old Testament* or `2` = *New Testament*. For now, applications that want to use this data will take care of localization and display, no text values are returned by the API.
  * **`section`**: will have one of the following values:
    * `1` = *Pentateuch*
    * `2` = *Historical Books*
    * `3` = *Wisdom Books*
    * `4` = *Prophets*
    * `5` = *Gospels*
    * `6` = *Acts of the Apostles*
    * `7` = *Letters of Saint Paul*
    * `8` = *Catholic Letters*
    * `9` = *Apocalypse*
    
    For now, applications that want to use this data will take care of localization and display, no text values are returned by the API.
  * **`book`**: display ready name of the Book of the Bible in the language of the Bible version being quoted from
  * **`bookabbrev`**: display ready abbreviated form of the Book of the Bible in the language of the Bible version being quoted from
  * **`booknum`**: the number of the Book of the Bible according to the **0 based index** of the Bible version being quoted from (not all versions have the same books in the same order).The value is returned as a number value ready to be used against index information for the Bible version being quoted from. The corresponding name of the Book of the Bible as used in the printed edition of this Bible version can be retrieved using the `/v3/metadata` API endpoint.
  * **`univbooknum`**: the number of the Book of the Bible according to the universally recognized Catholic version of the Canon of the Sacred Scriptures (*i.e. universally recognized by the Roman Catholic Church*). This is **not a 0 based index**, `1` = `Genesis`, therefore it is returned as a string rather than a number value, though it can be treated as a number.
  * **`chapter`**: display ready number of the chapter in the Book of the Bible in the Bible version that the verse is being quoted from
  * **`versedescr`**: not currently used, comes back as `null`. Could possible be used for scholarly notes associated with a Bible verse
  * **`verse`**: display ready number of the verse being quoted. *N.B. this is returned as a string because it will not always necessarily be a number value, there are verses that have letters in them. The value must be treated as a string and not as a number.* 
  * **`verseequiv`**: I'm not actually sure if this is currently being used or not, I believe the idea was to have a number value for those verses that have a letter in the verse number... Will mostly return a `null` value.
  * **`text`**: contains the actual text of the verse being quoted. May contain newline characters that may need to be dealt with. The `NABRE` version will contain it's own formatting tags that need to be dealt with, whether that means producing the proper formatting associated with these tags, or removing them to have a basic formatting. The legal requirements for usage of the `NABRE` version require the proper formatting to be used where possible. Please contact [the project author](mailto:admin@bibleget.io) for information on how to deal with these tags and their formatting.
  * **`version`**: the acronym of the Bible version being quoted from. To have information about the Bible version, the `/v3/metadata` API endpoint can be used.
  * **`text_plain`**: the same verse text with all formatting markup removed (derived from `text`). This is what keyword and semantic search operate on; use it where only the words are wanted, and `text` where the verse should be rendered with its formatting.
  * **`title1`**: the first-level section heading that precedes the verse, in editions that carry headings (e.g. LUZZI); empty when there is none.
  * **`title2`**: a second-level section heading under `title1`; empty when there is none.
  * **`title3`**: a third-level section heading under `title2`; empty when there is none.
  * **`title_position`**: `null` when the headings precede the verse (the usual case). When a heading falls in the middle of a verse, the 0-based character offset into `text` at which `title1`-`title3` are inserted: render `text[0:title_position]`, the headings, then `text[title_position:]`. Offsets count Unicode characters (formatting tags included) and always fall between tokens.
  * **`originalquery`**: the original query (Bible reference indicated in the `query` parameter of the sent request) that the endpoint received, which produced this result.
  * **`canonical_order`**: a per-response 1-based integer rank, partitioned per `version`, derived from the server's internal subverse-aware canonical-order key. When `version` is comma-separated, each version's results restart at `1`. Sort by this field client-side to recover canonical order — useful when results from a parallel `/v3/search/*` call have been re-sorted by relevance and you want to fold them back into a canonical-ordered display without a second request.
* **`errors`**: an array which may contain strings with any error messages that may have been produced, for example for badly formed Bible quotes or for unrecognized Bible versions. An application should always check if the array is not empty, and in that case have a way of displaying the errors to the end user so the end user can understand what is happening. In any case, if the application does a good job of filtering requests in order to send only valid requests to the server, the `errors` array should be empty.
* **`info`**: an object containing information not directly associated with the Bible verses returned, but rather with the endpoint itself. Three *key:value* pairs are currently returnd: 
  * **`ENDPOINT_VERSION`**: the version of the Endpoint against which the request was made. This can turn out to be useful information, since the data produced by the endpoint may change over time. It is useful to know which data is associated with which version of the endpoint. For example, if an application caches data returned by the endpoint, but there has been a change to the structure of the data in a new version of the API, the application would know how to deal with emptying the cache and requesting new data from the updated endpoint.
  * **`detectedNotation`**: this will echo back which notation was used and detected in the request, will have a value of `ENGLISH` (colon notation: `Jn 3:16,18`) or `EUROPEAN` (comma notation: `Jn 3,16.18`). A value of `MIXED` is bad and would mean that the endpoint engine was not able to determine the notation that was used. There will probably be some error messages associated with this kind of value.
  * **`bibleVersionsInfo`**: an object whose keys are the acronyms of the Bible versions supported. Associated with each key is a string of pipe separated values, when exploded or split these correspond with:
    1. The **Full name of the Bible version**
    2. The **year** in which this Bible version was published
    3. The two letter ISO 639-1 Code of the **language** of the Bible version (in lowercase letters)
    4. Whether this version of the Bible has an **Imprimatur** from an Ecclesiastical authority (0=false,1=true)
    5. Whether the canon for this version of the Bible is a CATHOLIC or a PROTESTANT canon (the books of the Bible are different between canons)
    6. Identification of the Copyright holder, if applicable
    7. Notes about this edition of the Bible. These might contain an indication of the source of the text.



## /v3/metadata
An API endpoint for querying metadata such as Bible versions that are available and their book/chapter/verse indexes. In v3, metadata is accessed via sub-routes rather than query parameters:

| Route | Description |
|-------|-------------|
| `/v3/metadata/biblebooks` | Book names and abbreviations in 25+ languages |
| `/v3/metadata/bibleversions` | Available Bible versions |
| `/v3/metadata/versionindex?versions=NABRE` | Chapter/verse indexes for specified versions |

Both `GET` and `POST` requests are supported. The endpoint is [CORS enabled](https://www.w3.org/wiki/CORS_Enabled), which means that ajax requests can be made directly against the endpoint without getting cross-domain restriction errors. [HSTS](https://en.wikipedia.org/wiki/HTTP_Strict_Transport_Security) is enforced on the whole BibleGet server, both for the website and the API endpoints, so only the `https` protocol can be used for requests. Since the certificate used on the server is a **Let’s Encrypt issued certificate**, it should be recognized by most platforms, this is not however the case for many **Java runtimes** in which the `keystore` often does **not** have a copy of the **Let’s Encrypt CA or Intermediate certificate** ([see here](https://stackoverflow.com/a/34111150/394921)). In these cases, it may be necessary for the application to ensure that a copy of the Let’s Encrypt CA or Intermediate certificate is installed to the keystore in order for valid requests to be made to the BibleGet API endpoint.

### PARAMETERS
* **`versions`**: *(required for `/v3/metadata/versionindex`)* indicates for which Bible versions indices data should be returned. This parameter’s value can be either a single version or a comma separated list of versions. The possible values can be retrieved from the `/v3/metadata/bibleversions` endpoint.
* **`return`**: *(optional)* indicates the format in which the structured data should be returned. This parameter takes one of three values: `json`, `xml`, or `html`. If left out, this parameter will default to `json`.  Rather than using this parameter, it is recommended to set the **`Accept`** header to the desired type for the response data. The **Accept** header can be set to **`application/json`**, **`application/xml`**, or **`text/html`**.

### STRUCTURE OF THE RETURNED DATA
I will only take into consideration, for sake of simplicity, the structure of JSON data.

1. Keys returned when `query=biblebooks` are: `languages`, `results`, `errors`, and `info`.

* **`languages`**: an array containing the languages supported by the main BibleGet endpoint, for the names of the Books of the Bible. The single languages are returned in the English form, all caps. The **implict numbered index** of this array will be useful for the data associated with the `results` key. 

    Example of data returned from the query **https://query.bibleget.io/v3/metadata/biblebooks** relative to the `languages` key:

    ```javascript
    {"languages":["ENGLISH","AFRIKAANS","ALBANIAN","AMHARIC","ARABIC","CHINESE","CROATIAN","CZECH","FILIPINO","FRENCH","GERMAN","GREEK","HUNGARIAN","ITALIAN","JAPANESE","KOREAN","LATIN","POLISH","PORTUGUESE","ROMANIAN","RUSSIAN","SPANISH","TAMIL","THAI","VIETNAMESE"]}
    ```

* **`results`**: an array containing information about the names of the Bible books that can be used to make queries to the main endpoint. The **implict numbered index** of this array corresponds with the Bible books universally recognized by the Roman Catholic Church. Bible versions used by evangelicals will generally have a few less Bible books, so the index of reference is the Canon of the Scriptures as recognized by the Roman Catholic Church. 
  * Each element of this array will again be another array whose **implicit numbered index** corresponds with the **LANGUAGES** supported by the main endoint, and that can be found in the `languages` key of the returned data. 
    * And again, each element of the second nested array will be a third array in which:
      1. The first element will be a pipe separated list of the possible Full names of the book in the given language (if there are multiple possible forms that is; the pipe will be not be present if there is not a list of values)
      2. The second element will be a pipe separated list of the possible abbreviated forms of the book in the given language (if there are multiple possible forms that is; the pipe will be not be present if there is not a list of values)
      3. Any other elements will not be pipe separated lists but single strings of the possible alternate forms whether full or abbreviated ??? [note to myself: double check this, what was the reasoning behind this kind of structuring of the data?]

    Example of data returned from the query **https://query.bibleget.io/v3/metadata/biblebooks** relative to the `results` key:

    ```javascript
    { // the main object returned by the endpoint
      "results": [  // the results key contains an array, the elements of which can be used to reconstruct the Canon of the Scriptures as recognized by the Roman Catholic Church
        [ // the first element [0] corresponds with the first book of the Bible, according to the Roman Catholic Canon, the Book of Genesis, and is again an array
          ["Genesis","Gen","Genesis"],          //the first element [0] is an array that contains forms of the book name in the ENGLISH language
          ["Génesis","Gn","Génesis"],           //the second element [1] is an array that contains forms of the book name in the AFRIKAANS language
          ["Zanafilla","Gen","Zanafilla"],      //the third element [2] is an array that contains forms of the book name in the ALBANIAN language
          ["","",""],                           //the fourth element [3] is an array that contains forms of the book name in the AMHARIC language (there actually isn't any data!)
          ["تكوين","Gen","تكوين"],             //the fifth element [4] is an array that contains forms of the book name in the ARABIC language 
          ["創世紀","Gen","創世紀"],             //the sixth element [5] is an array that contains forms of the book name in the CHINESE language
          ...                                   //and so on, using the array of the languages key as a reference
          ["Genesi","Gen | Gn | Ge","Genesi","Gen","Gn","Ge"], //the nth element contains forms of the book name in the ITALIAN language, note that the first element of the array is a simple string (there is only one form of the full name), but the second element is a pipe separated list of possible abbreviated forms
          ...
        ],
        ...
        [ // the nth element of the array corresponds with the book of Ecclesiastes
          ["Ecclesiastes | Qoelet","Eccl | Qo","Ecclesiastes","Qoelet","Eccl","Qo"],  //the first element [0] is an array that contains forms of the book name in the ENGLISH language, note that the first element [0] of this array is a pipe separated list of possible forms of the full name of the book, the second element [1] is a pipe separated list of the possible abbreviated forms of the book name, following are all the single strings of these possible forms whether full or abbreviated
          ...
        ]
        ...
      ] //end of the results array
    }
    ```

* **`errors`**: an array that will contains strings of errors that may have been generated from improper usage of the endpoint, unrecognized requests (or possibly even server / database errors if any). When the API endpoint is used correctly this should generally be an empty array, developers should always check against this array to display any relevant error messages to end users so they understand what might be happening when something doesn't seem to be working correctly, and they can contact the developer with the relevant error messages produced

* **`info`**: an object containing information not directly associated with the Bible verses returned, but rather with the endpoint itself. For now only one *key:value* pair is returned with the current version of the endpoint itself: `"ENDPOINT_VERSION":"v4.0.0"`. This may be useful information because the data produced by the endpoint may change over time, it is useful to know which data is associated with which version of the endpoint. For example, if an application caches data returned by the endpoint, but there has been a change to the structure of the data in a new version of the API, the application would know how to deal with emptying the cache and requesting new data from the updated endpoint.

2. Keys returned when `query=bibleversions` are: `validversions`, `validversions_fullname`, `copyrightversions`, `errors`, `info` (if the `results` key is present it will be an empty array, it is not useful here). Example data returned:

    ```javascript
    {"results":[],"errors":[],"info":{"ENDPOINT_VERSION":"v4.0.0"},"validversions":["CEI2008","DRB","LUZZI","NABRE","NVBSE","VGCL","BLPD"],"validversions_fullname":{"CEI2008":"Conferenza Episcopale Italiana|2008|it|1|CATHOLIC|Fondazione di Religione “Santi Francesco d’Assisi e Caterina da Siena”|source: https:\/\/www.bibbiaedu.it","DRB":"Douay–Rheims Challoner Revision|1752|en|1|CATHOLIC||The Douay–Rheims is a translation of the Bible from the Latin Vulgate into English made by members of the English College, Douai, in the service of the Catholic Church. The New Testament portion was published in Reims, France, in 1582, in one volume with extensive commentary and notes. The Old Testament portion was published in two volumes twenty-seven years later in 1609 and 1610 by the University of Douai. The Whole Revised and Diligently Compared with the Latin Vulgate by Bishop Richard Challoner 1749-1752\r\nsource: http:\/\/www.gutenberg.org\/ebooks\/1581\r\nsource: http:\/\/catholicbible.online\/","LUZZI":"Riveduta - Luzzi|1924|it|0|PROTESTANT||","NABRE":"New American Bible - Revised Edition|2011|en|1|CATHOLIC|United States Conference of Catholic Bishops|","NVBSE":"Nova Vulgata - Bibliorum Sacrorum Editio|1986|la|1|CATHOLIC|Libreria Editrice Vaticana|source: http:\/\/www.vatican.va\/archive\/bible\/nova_vulgata\/documents\/nova-vulgata_index_lt.html","VGCL":"Vulgata Clementina|1592|la|1|CATHOLIC||There is a single, definitive Clementine text, namely the Editio Typica published by the Typographus Vaticanus in 1598 under the title \"Biblia Sacra Vulgatæ editionis, Sixti V Pontificis Maximi jussu recognita et edita\". However, the text here has necessarily been derived from later sources, principally that edited by A. Colunga and L. Turrado (La Editorial Católica, Madrid, 1946). For dubious readings, the editions of C. Vercellone (Typis S. Congregationis de Propaganda Fide, Rome, 1861) and M. Hetzenauer (Pustet & Co, 1914) were also consulted. Only the canonical books are included (many printed versions include an appendix with the apocryphal books Oratio Manassæ and Esdræ III and IV).","BLPD":"Libro del Pueblo de Dios|2015|es|1|CATHOLIC|Fundación Palabra de Vida y Editorial Verbo Divino|La Fundación Palabra de Vida se creó para la difusión de “El Libro del Pueblo de Dios. La Biblia”, una traducción que llevó a dos de sus  miembros, los Padres Alfredo Bernardo Trusso y Armando Jorge Levoratti, veintidos años de intenso trabajo. Lógicamente en un tiempo en el cual no había computadoras y las imprentas no tenían la tecnología que tienen hoy en día.\r\nEsta traducción fue aceptada inmediatamente en nuestro país y fue así que la Conferencia Episcopal Argentina la reconoció como texto oficial de la Iglesia. Y no sólo nuestro país, sino también las Conferencias Episcopales de Chile, Paraguay y Uruguay.\r\nAños más tarde del fallecimiento del Padre Trusso, el Padre Levoratti se dedicó a actualizar varias introducciones y notas de este Libro. Y a raíz de esta nueva  versión se puso en contacto con la Editorial Verbo Divino y le cedió sus derechos de la traducción. Por su parte el Padre Trusso había cedido sus derechos a la Fundación.\r\nEl P. Levoratti junto con los otros miembros de la Fundación reunidos con la Editorial Verbo Divino decidieron titularla “La Biblia. Libro del Pueblo de Dios”, para seguir la continuidad de la traducción original. El Padre Levoratti falleció hace ya unos años.\r\nLa edición “El Libro del Pueblo de Dios. La Biblia”, que nos edita la Editorial San Pablo, sigue teniendo vigencia  con las introducciones parciales a los principales capítulos, mientras que en la posterior fueron agregadas a las notas."},"copyrightversions":["CEI2008","NABRE","NVBSE","BLPD"]}
    ```

* **`validversions`**: an array containing the acronyms of the Bible versions supported by the BibleGet main endpoint
* **`validversions_fullname`**: an object whose keys are the acronyms of the Bible versions supported. Associated with each key is a string of pipe separated values, when exploded or split these correspond with:
  1. The **Full name of the Bible version**
  2. The **year** in which this Bible version was published
  3. The two letter ISO 639-1 Code of the **language** of the Bible version (in lowercase letters)
  4. Whether this version of the Bible has an **Imprimatur** from an Ecclesiastical authority (0=false,1=true)
  5. Whether the canon for this version of the Bible is a CATHOLIC or a PROTESTANT canon (the books of the Bible are different between canons)
  6. Identification of the Copyright holder, if applicable
  7. Notes about this edition of the Bible. These might contain an indication of the source of the text.
* **`copyrightversions`**: an array containing the acronyms of Bible versions that have a copyright holder, the usage of which is regulated under a legally binding agreement with the copyright holder. For example, some copyright holders (usually Episcopal Conferences for Catholic versions) may request that no more than a certain number of verses be issued from a single request to the endpoint (in other words, please don't try to copy the whole Bible through the BibleGet endpoint!). Enforcement of the usage required by the copyright holder is done by the endpoint itself, so applications cannot overcome these limits. If the owner of the endpoint notices that an application attempts in a sly manner to overcome these limitations, access to the main API endpoint may be denied to the application and authorization mechanisms will be necessarily put in place for usage of the endpoints. We are assuming a model of responsible usage for the time being, but if it becomes necessary access will be restricted and authorization will be required.
* **`errors`**: an array that will contains strings of errors that may have been generated from improper usage of the endpoint, unrecognized requests (or possibly even server / database errors if any). When the API endpoint is used correctly this should generally be an empty array, developers should always check against this array to display any relevant error messages to end users so they understand what might be happening when something doesn't seem to be working correctly, and they can contact the developer with the relevant error messages produced
* **`info`**: an object containing information not directly associated with the Bible verses returned, but rather with the endpoint itself. For now only one *key:value* pair is returned with the current version of the endpoint itself: `"ENDPOINT_VERSION":"v4.0.0"`. This may be useful information because the data produced by the endpoint may change over time, it is useful to know which data is associated with which version of the endpoint. For example, if an application caches data returned by the endpoint, but there has been a change to the structure of the data in a new version of the API, the application would know how to deal with emptying the cache and requesting new data from the updated endpoint.

3. Keys returned when `query=versionindex` and assuming usage of the second required parameter (for example `versions=NABRE`) are: `indexes`, `info`, `errors` (if the `results` key is present it will be an empty array, it is not useful here). Example data returned:

    ```javascript
    {"indexes":{"NABRE":{"abbreviations":[...],"biblebooks":[...],"chapter_limit":[...],"verse_limit":[...],"book_num":[..]}},"results":[],"errors":[],"info":{"ENDPOINT_VERSION":"v4.0.0"}}
    ```

* **`indexes`**: an object the ***keys*** of which are the ***acronyms*** of the ***requested Bible versions***, and whos corresponding values are objects with the index information associated with that Bible version. The keys of these last objects are: `abbreviations`, `biblebooks`, `chapter_limit`, `verse_limit`, `book_num`
  * **`abbreviations`**: an array containing the abbreviations of the books of the Bible as found in the published edition of this version of the Bible. These may not necessarily always be used as is for making requests to the main API endpoint because there is some possibility that they may conflict with other abbreviations used by other versions of the Bible in other languages for a different book of the Bible. These are only useful for displaying the exact abbreviations for that version of the Bible. For verification of the validity of a request made to the main API endpoint, the abbreviations produced from the request `query=biblebooks` should be used.
  * **`biblebooks`**: an array containing the full names of the books of the Bible as found in the published edition of this version of the Bible. The implicit numbered index of this array will not necessarily correspond with that of the Canon of the Scriptures as recognized by the Roman Catholic Church and as produced from the request `query=biblebooks`, because some evangelical versions for example may not have all of the books of the Bible as per the Canon recognized by the Roman Catholic Church.
  * **`chapter_limit`**: an array of number values which indicate the last possible chapter for each of the books listed in the above mentioned `biblebooks` array (or in the above mentioned `abbreviations` array). Again, the implicit numerical index of these values will not necessarily correspond with that of the Canon of Scriptures as recognized by the Roman Catholic Church, if the version of the Bible being quoted from does not have all of the books recognized by this same Canon. Each of these values is the actual last chapter of each of the books of the Bible in this version of the Bible, so it is not a zero based index number but it is the actual number of the last chapter of the book
  * **`verse_limit`**: an array of arrays, where the implicit numerical index of each array corresponds with the books listed in the above mentioned `biblebooks` array (or in the above mentioned `abbreviations` array). The internal arrays contain numerical values, the number of values found in each internal array corresponds with the number of chapters for each of these same books. So if the book of Genesis has 50 chapters (as we found out from the `chapter_limit` key), there will be 50 values in the first internal array within the `verse_limit` array. Each one of these 50 values indicates the verse limit (as in the last possible verse) for each of the 50 chapters in the book of Genesis. The same goes for each of the internal arrays contained herein. Again, the numbers in the internal arrays indicate the actual number of the last verse, it is not a zero based index.
  * **`book_num`**: an array containing the number of each book as it would be in the Canon of the Scriptures as recognized by the Roman Catholic Church. These numbers are not based on a zero based index. 1 = Genesis, 2 = Exodus, etc. This can be very helpful in trying to glue all of the metadata information together, between valid book names that can be used with their Roman Catholic Canon based index, and actual book names in a single version of the Bible where the number of elements might not be the same as those in the Roman Catholic Canon.
* **`errors`**: an array that will contains strings of errors that may have been generated from improper usage of the endpoint, unrecognized requests (or possibly even server / database errors if any). When the API endpoint is used correctly this should generally be an empty array, developers should always check against this array to display any relevant error messages to end users so they understand what might be happening when something doesn't seem to be working correctly, and they can contact the developer with the relevant error messages produced
* **`info`**: an object containing information not directly associated with the Bible verses returned, but rather with the endpoint itself. For now only one *key:value* pair is returned with the current version of the endpoint itself: `"ENDPOINT_VERSION":"v4.0.0"`. This may be useful information because the data produced by the endpoint may change over time, it is useful to know which data is associated with which version of the endpoint. For example, if an application caches data returned by the endpoint, but there has been a change to the structure of the data in a new version of the API, the application would know how to deal with emptying the cache and requesting new data from the updated endpoint.

>N.B. Applications or plugins that wish to use the main API endpoint should CACHE the information returned by the METADATA endpoint. This data does not change often, there is no need to request it for every Bible quote. It can be a good idea to refresh this information about, let's say once a month, or create a user interface with a button that will allow the end user to refresh the information from the server if they think the cached information might be old.

## /v3/search
An API endpoint for issuing search requests using keywords, reachable at https://query.bibleget.io/v3/search.

Both `GET` and `POST` requests are supported. The endpoint is [CORS enabled](https://www.w3.org/wiki/CORS_Enabled), which means that ajax requests can be made directly against the endpoint without getting cross-domain restriction errors. [HSTS](https://en.wikipedia.org/wiki/HTTP_Strict_Transport_Security) is enforced on the whole BibleGet server, both for the website and the API endpoints, so only the `https` protocol can be used for requests. Since the certificate used on the server is a **Let's Encrypt issued certificate**, it should be recognized by most platforms, this is not however the case for many **Java runtimes** in which the `keystore` often does **not** have a copy of the **Let's Encrypt CA or Intermediate certificate** ([see here](https://stackoverflow.com/a/34111150/394921)). In these cases, it may be necessary for the application to ensure that a copy of the Let's Encrypt CA or Intermediate certificate is installed to the keystore in order for valid requests to be made to the BibleGet API endpoint.

### PARAMETERS
* **`keyword`**: *(required)* indicates the keyword that will be searched in the text of the Bible verses
* **`match`**: *(optional)* matching strategy.
  * `fulltext` (default): language-aware full-text search with stemming, accepting `websearch_to_tsquery` syntax (quoted phrases, `OR`, `-`).
  * `boolean`: full-text search with native PostgreSQL operators (`&`, `|`, `!`, `<->`, `:*`).
  * `exact`: regex word-boundary match (no stemming, no minimum length).
* **`exactmatch`**: *(legacy, optional)* `exactmatch=true` is preserved as an alias for `match=exact`. Accepts both string values (`"true"`, `"false"`) and native booleans in JSON request bodies. New code should use `match` directly.
* **`version`**: *(required)* the Bible version to search in. Comma-separated values (e.g. `NABRE,CEI2008`) search across multiple versions; results from each share a per-version `canonical_order` partition. All listed versions must share the same `ts_language` — mixed-language requests return a `422` because querying English text against an Italian dictionary returns silent zero results otherwise.
* **`return`**: *(optional)* indicates the format in which the structured data should be returned. This parameter takes one of three values: `json`, `xml`, or `html`. If left out, this parameter will default to `json`. Rather than using this parameter, it is recommended to set the **`Accept`** header to the desired type for the response data. The **Accept** header can be set to **`application/json`**, **`application/xml`**, or **`text/html`**.


### STRUCTURE OF THE RETURNED DATA
The data is structured in a similar manner to the main API endpoint (`/v3/quote`), with two additional per-row fields: `score` and `canonical_order`.

* **`results`**: an array containing the data associated with the single verses that contain the keyword that was searched for within the requested Bible version, whether as a full match or as a match within a word (e.g. a search for the keyword `light` will first return Bible verses that contain exactly the word `light`, then verses that contain the word `lights` seeing that *light* can be found in *lights*). The objects contained in this array are exactly the same as those returned by the main API endpoint, for example a request to https://query.bibleget.io/v3/search?keyword=light&version=NABRE will give as first result in the `results` array:

    ```javascript
    {"testament":"1","section":"1","book":"Genesis","chapter":"1","versedescr":null,"verse":"3","verseequiv":null,"verseorigin":null,"text":"Then God said: Let there be light, and there was light. ","title1":"","title2":"","title3":"","version":"NABRE","bookabbrev":"Gn","booknum":0,"univbooknum":"1","originalquery":"Gn1:3"}
    ```
    
    The `originalquery` key in this case will simply be a reference to the single verse for that search result.

    Each row also carries:

    * **`score`** *(`float | null`)*: PostgreSQL `ts_rank_cd` cover-density score. Populated for `match=fulltext` and `match=boolean`; `null` for `match=exact` (regex word-boundary match has no relevance signal). Raw values, query-relative — they are not portable across queries. Higher = more relevant. Sort by `score DESC` client-side to recover relevance ordering.
    * **`canonical_order`** *(`int`)*: per-response 1-based rank, partitioned per `version`, derived from the server's internal subverse-aware canonical-order key. When you sort by `score`, this lets you flip back to canonical order without a second request.

* **`errors`**: an array that will contains strings of errors that may have been generated from improper usage of the endpoint, unrecognized requests (or possibly even server / database errors if any). When the API endpoint is used correctly this should generally be an empty array, developers should always check against this array to display any relevant error messages to end users so they understand what might be happening when something doesn't seem to be working correctly, and they can contact the developer with the relevant error messages produced.

* **`info`**: an object containing a kind of metadata information about the search that was performed.

    ```javascript
    {"ENDPOINT_VERSION":"v4.0.0","keyword":"light","version":"NABRE"}
    ```

    * **`ENDPOINT_VERSION`**: the current version of the API endpoint. This may be useful information because the data produced by the endpoint may change over time, it is useful to know which data is associated with which version of the endpoint. For example, if an application caches data returned by the endpoint, but there has been a change to the structure of the data in a new version of the API, the application would know how to deal with emptying the cache and requesting new data from the updated endpoint.
    
    * **`keyword`**: just echoes back the keyword that was used to perform the search
    
    * **`version`**: just echoes back the acronym of the Bible version that the search was performed against


## /v3/search/keyword, /v3/search/semantic, /v3/search/similar, /v3/search/hybrid

Four sibling search endpoints share a coherent response shape (`score`, `canonical_order`, comma-separated `version`):

| Endpoint | Source | Score |
|---|---|---|
| `/v3/search/keyword` | full-text + stemming via PostgreSQL `to_tsvector` | `ts_rank_cd` cover-density (raw, query-relative; `null` for `match=exact`) |
| `/v3/search/semantic` | natural-language query embedded into a vector via the embedding microservice | `1 - cosine_distance` against pre-computed verse embeddings (in `[0,1]`, query-relative) |
| `/v3/search/similar` | a verse reference's pre-computed embedding | `1 - cosine_distance` against the rest of the version (or any additional listed versions) |
| `/v3/search/hybrid` | the same `query=` run through the keyword (`match=fulltext`) and semantic retrievers | Reciprocal Rank Fusion `Σ w_i / (k + rank_i)` (raw, small, relative ordering only) |

`/v3/search/hybrid` takes `query`, `version`, `limit` (default 20, max 100), `k` (RRF constant, default 60), `keyword_weight` / `semantic_weight` (default 1.0 each; `0` skips that leg, not both 0), and `/v3/search/semantic`'s `model` and `threshold`. Each leg fetches `min(300, max(limit × 3, 50))` candidates before fusion. Every row adds a `components` object with each leg's `{rank, score}`, or `null` when that leg did not retrieve the row. Queries shorter than 4 characters run the semantic leg only; an unavailable embedding service returns 503 (use `semantic_weight=0` for keyword-only).

`/v3/search` is preserved as a backward-compat alias for `/v3/search/keyword` (with `exactmatch=true` mapping to `match=exact`). The full per-endpoint parameter and response schema is in [`openapi.json`](./openapi.json).
