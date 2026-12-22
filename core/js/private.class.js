/**
 * Set of configuration default, variables and functions
 * @namespace jeedom.private
 */
const _init = function(_param, _default) {
  return (typeof _param == 'number') ? _param : (typeof _param != 'boolean' || _param) && (_param !== false && _param || _default || '');
}


jeedom.private = {
  /**
   * Default parameters for all API functions
   * These values are merged with passed values in function call
   * @example default_params = {
   *      async : true,         // async ajax call (sync ajax deprecated: https://xhr.spec.whatwg.org/)
   *      type : 'POST',        // data transmission
   *      dataTye : 'json',     // data type
   *      error : jeedom.private.fn_error, // on error Callback
   *      success : function (_data) {      // on success Callback
   *          return _data;
   *      },
   *      complete : function () {}        // end Callback
   * };
   */
  default_params: {
    async: true,
    type: 'POST',
    dataType: 'json',
    pre_success: function(_data) {
      return _data;
    },
    success: function(_data) {},
    post_success: function(_data) {},
    complete: function() {},
    error: function(_data) {
      //API error or wrong ajax return
      console.log(_data);
    }
  },
  /**
   * Object returned if no error
   */
  API_end_successful: 'API\'s call went alright, AJAX is running or ended if {async : false} ! Doesn\'t mean it\'s going to work as expected... It depends on your parameters, none traitment has been made.',
  code: 42,
  no_result: '',
  no_error_code: 'No error code has been sent.'
};

/**
 * Conversion function on error
 * Convert ajax return into object
 */
jeedom.private.handleAjaxErrorAPI = function(_request, _status, _error) {
  if (_request.status === 503 && (_request.headers?.has('X-Jeedom-Restore') || _request.getResponseHeader?.('X-Jeedom-Restore'))) {
    return { type: 'AJAX', code: 503, message: '{{Restauration en cours}}' };
  }
  if (_request.status && _request.status != '0') {
    if (_request.responseText) {
      return {
        type: 'AJAX',
        code: jeedom.private.code,
        message: _request.responseText
      };
    } else {
      return {
        type: 'AJAX',
        code: jeedom.private.code,
        message: _request.status + ' : ' + _error
      };
    }
  }
  return {
    type: 'AJAX',
    code: jeedom.private.code,
    message: 'Unknown error'
  };
}


/**
 * Return API Ajax parameters according to caller parameters
 */
jeedom.private.getParamsAJAX = function(_params) {
  // Special case parameter type
  let typeInData = false;
  if (!['POST', 'GET'].includes(_params.type)) {
    typeInData = true;
    _params.data = _params.data || {};
    _params._type = _params.type; //Get initial type
    _params.type = 'POST'; //Use POST
  }

  const paramsAJAX = {
    type: _params.type,
    dataType: _params.dataType,
    async: _params.async,
    global: _params.global,
    noDisplayError: _params.noDisplayError || false,
    error: function(_request, _status, _error) {
      _params.error(jeedom.private.handleAjaxErrorAPI(_request, _status, _error));
    },
    success: function(data) {
      data = _params.pre_success(data);
      if (data.state != 'ok') {
        _params.error({
          type: 'PHP',
          message: data.result || 'Error - ' + jeedom.private.no_result || '',
          code: data.code || jeedom.private.no_error_code || ''
        });
      } else {
        //Directly send data object to caller
        let result = _init(data.result, jeedom.private.no_result);

        if (data.result === false) {
          result = false;
        }

        _params.success(result);
      }
      _params.post_success(data);
    },
    complete: _params.complete,
    data: {}
  };

  if (typeInData) {
    paramsAJAX.data.type = _params._type;
  }

  return paramsAJAX;
}

/**
 * Check if parameter value verify regex expression
 * Recursive for value as array or object
 * Must be secured in try/catch(e)
 *
 * Console example test
 * try { jeedom.private.checkParamsValue({value : [{test : 'check', test2 :'eeee'},{test : 'oefop', test2 : 'kfefe', test3 : 10}], regexp : /a|e|ch|1|zec/}); } catch(e) { console.log(e); }
 *
 * @param {Object} _params
 * @param _params.value : value of parameter to test
 * @param {Object} _params.regexp : regex to check
 * @param {string} [_params.name] : optionnal parameter name to test
 */
jeedom.private.checkParamValue = function(_params) {
  try {
    checkParamsRequired(_params, ['value', 'regexp']);
  } catch (e) {
    throw {
      type: 'API',
      code: jeedom.private.code,
      message: 'Error in SARA JS API. Uncomplete specified parameters in checkParamValue. ' + e.message
    };
  }

  let value = _params.value;
  const regexp = _params.regexp;
  const name = _params.name || 'One parameter';

  if (typeof value == 'object') {
    //Recursivity for array or object
    for (const i in value) {
      checkParamValue({
        name: name,
        value: value[i],
        regexp: regexp
      });
    }
  } else {
    /*
      Value to string conversion
      To check if in array, use regex /word_1|word_2|word_3|word_4/
    */
    value += '';
    if (regexp.test(value) === false) {
      throw {
        type: 'API',
        code: jeedom.private.code,
        message: name + ' isn\'t correct (doesn\'t match : ' + regexp.toString() + '). `' + value + '` received.'
      };
    }
  }
}

/**
 * Check if all required parameters are in _params object
 *
 * Each function must call checkParamsRequired after string[] creation with required params
 *
 * @return {Object} ret : check result
 * @return {boolean} ret.result : are all required parameters present
 * @return {Object[]} ret.missing : set of missing options
 * @return {string} ret.missing.name : missing parameter name
 * @return {boolean} ret.missing.optional : is missing parameter optionnal
 * @return {number} ret.missing.group : parameter associated group. 0 for required parameters, n for optionnal parameters. same for all same member group, need at least one defined or function fail
 * @return {string} ret.missing.toString : return missing parameter as string (used for display)
 */
jeedom.private.checkParamsRequired = function(_params, _paramsRequired) {
  const missings = Array();
  const group = Array();
  let missingAtLeastOneParam = false;
  let optionalGroupNumber = 0;
  let ok = null;
  for (const key in _paramsRequired) {
    if (typeof _paramsRequired[key] === 'object') {
      optionalGroupNumber++;
      ok = false;
      //One is enough, but need all present / missing parameters:
      for (const key2 in _paramsRequired[key]) {
        if (_params.hasOwnProperty(_paramsRequired[key][key2])) {
          ok = true;
        } else {
          missings.push({
            name: _paramsRequired[key][key2],
            optional: true,
            group: {
              id: optionalGroupNumber
            }
          });
        }
      }

      //Is group checked:
      group[optionalGroupNumber] = {
        checked: ok
      };

      //Does one required parameter is missing
      if (!ok) {
        missingAtLeastOneParam = true;
      }
    } else if (!_params.hasOwnProperty(_paramsRequired[key])) {
      missings.push({
        name: _paramsRequired[key],
        optional: false,
        group: {
          id: 0,
          checked: false
        }
      });
      missingAtLeastOneParam = true;
    }
  }

  if (missingAtLeastOneParam) {
    let tostring = 'Parameters missing : ';
    let miss = null;
    for (const i in missings) {
      miss = missings[i];
      tostring += miss.name + ' ';

      //If optionnal parameter, define if optionnal group is set
      const checkedstring = miss.optional && (group[miss.group.id].checked) ? 'yes' : 'no' || '';
      tostring += (miss.optional) ? '[optional, group=' + miss.group.id + ' checked=' + checkedstring + ']' : '[needed]';
      tostring += ', ';
    }
    //Ensure no ending comma / space:
    tostring = tostring.substring(0, tostring.length - 2);
    throw {
      type: 'API',
      code: jeedom.private.code,
      message: tostring
    };
  }
  return;
}

/**
 * Check global
 * Must be secured in try/catch(e)
 */
jeedom.private.checkAndGetParams = function(_params, _paramsSpecifics, _paramsRequired) {
  //Throw execption if error
  jeedom.private.checkParamsRequired(_params, _paramsRequired || []);
  //Merge default and function specific parameters
  const params = domUtils.extend({}, jeedom.private.default_params, _paramsSpecifics, _params || {});

  for (const attr in params) {
    params[attr] = (typeof params[attr] == 'object') ? JSON.stringify(params[attr]) : params[attr];
  }

  const paramsAJAX = jeedom.private.getParamsAJAX(params);

  return {
    params: params,
    paramsAJAX: paramsAJAX
  };
}

/**
 * Generic function : check parameters and values
 */
jeedom.private.checkParamsValue = function(_params) {
  if (Object.prototype.toString.call(_params) == '[object Object]') {
    jeedom.private.checkParamValue(_params);
  } else {
    for (const i in _params) {
      jeedom.private.checkParamValue(_params[i]);
    }
  }
}